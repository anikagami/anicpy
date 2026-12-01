<?php

namespace App\Integrations\Pairing;

use App\Enums\DeviceAuthorizationState;
use App\Integrations\Contracts\AuthorizationCodeProvider;
use App\Integrations\Exceptions\ProviderException;
use App\Integrations\ProviderRegistry;
use App\Models\Connection;
use Illuminate\Support\Str;
use LogicException;

/**
 * Pairs accounts with providers that authorize by redirect and callback.
 *
 * The administrator is sent to the provider's own page and comes back to the callback with a code. What ties the
 * two requests together is kept in the administrator's own session, so the callback is only honoured in the browser
 * that started the pairing: a random state names the pairing and is checked when the administrator returns, and it is
 * used up by the first return, whatever its outcome. The session also remembers the PKCE code verifier and which
 * connection a reconnect may replace the credentials of.
 *
 * When the callback cannot be reached, the administrator can paste the address the browser was sent to instead, and the
 * same values are read from it. Only one pairing is waited for at a time: starting another replaces the one before it.
 *
 * The outcome is reported as device pairing reports it, with the same progress and states.
 */
class AuthorizationCodePairing
{
    /**
     * The session key under which the pairings that await their callback are kept, by state.
     */
    private const SESSION_KEY = 'oauth.pending';

    /**
     * The shape of a state, which is checked before it is used as part of a session key.
     */
    private const STATE_PATTERN = '/^[A-Za-z0-9]{40}$/';

    /**
     * How long a started pairing is still offered for finishing by a pasted address, in minutes.
     */
    private const AWAITING_MINUTES = 15;

    public function __construct(
        private readonly ProviderRegistry $registry,
        private readonly PairedConnectionSaver $saver,
    ) {}

    /**
     * Start a pairing and get the address of the provider's authorization page to send the administrator to.
     *
     * A reconnect names the connection whose credentials may be replaced. The pairing remembers it, so an approval
     * can only ever attach credentials to that connection's own account.
     *
     * @throws ProviderException When the provider does not pair by authorization code or is not configured.
     */
    public function start(string $provider, ?Connection $reconnecting = null): string
    {
        if ($reconnecting !== null && $reconnecting->provider !== $provider) {
            throw new ProviderException('The connection belongs to a different provider.');
        }

        $authentication = $this->registry->authentication($provider);

        if (! $authentication instanceof AuthorizationCodeProvider) {
            throw new ProviderException("Provider [{$provider}] does not pair by authorization code.");
        }

        $state = Str::random(40);
        $codeVerifier = Str::random(64);

        $url = $authentication->authorizationUrl($state, $codeVerifier);

        session()->put(self::SESSION_KEY, [$state => [
            'provider' => $provider,
            'code_verifier' => $codeVerifier,
            'connection' => $reconnecting?->id,
            'started_at' => now()->getTimestamp(),
        ]]);

        return $url;
    }

    /**
     * Finish the pairing the administrator returned to the callback of.
     *
     * The state is used up first. A return that names no pairing of this session, or one of another provider than
     * the callback it came to, ends as failed without contacting anyone. The provider reports a refusal, most
     * often the administrator denying the request, as an error code instead of a code. Otherwise the code is exchanged
     * and the account saved, exactly as an approved device code is. Messages are already sanitized.
     */
    public function complete(string $provider, string $state, ?string $code, ?string $error): PairingProgress
    {
        $pending = preg_match(self::STATE_PATTERN, $state) === 1 ? session()->pull(self::SESSION_KEY.".{$state}") : null;

        if (! is_array($pending) || ($pending['provider'] ?? null) !== $provider) {
            return new PairingProgress(DeviceAuthorizationState::Failed, message: __('This authorization is not valid any more. Add the account again.'));
        }

        $connectionId = is_int($pending['connection'] ?? null) ? $pending['connection'] : null;
        $name = $this->registry->displayName($provider);
        $retry = $connectionId === null ? __('Add the account again.') : __('Reconnect the account again.');

        if ($error !== null) {
            return $error === 'access_denied'
                ? new PairingProgress(DeviceAuthorizationState::Denied, message: __('The connection was denied in :provider.', ['provider' => $name]).' '.$retry)
                : new PairingProgress(DeviceAuthorizationState::Failed, message: __(':provider refused the connection (:error).', ['provider' => $name, 'error' => $this->errorCode($error)]).' '.$retry);
        }

        $reconnecting = $connectionId === null ? null : Connection::query()->find($connectionId);

        if ($connectionId !== null && $reconnecting === null) {
            return new PairingProgress(DeviceAuthorizationState::Failed, message: __('That connection no longer exists.'));
        }

        try {
            $authentication = $this->registry->authentication($provider);

            if (! $authentication instanceof AuthorizationCodeProvider) {
                throw new ProviderException("Provider [{$provider}] does not pair by authorization code.");
            }

            if ($code === null || trim($code) === '') {
                throw new ProviderException(__(':provider did not send an authorization code.', ['provider' => $name]));
            }

            $credentials = $authentication->exchangeCode($code, $pending['code_verifier']);

            $connection = $this->saver->save($provider, $credentials, $reconnecting);
        } catch (ProviderException $exception) {
            return new PairingProgress(DeviceAuthorizationState::Failed, message: $exception->getMessage().' '.$retry);
        }

        return new PairingProgress(DeviceAuthorizationState::Completed, connection: $connection, reconnected: ! $connection->wasRecentlyCreated);
    }

    /**
     * Finish the pairing from the address the administrator pasted after the callback could not be reached.
     *
     * The provider is the one the state was issued for, since the pasted address may be on any host. Text that is not
     * the address of a return gets null and touches nothing, so that the administrator can paste again.
     */
    public function completeFromLink(string $link): ?PairingProgress
    {
        $redirect = RedirectLink::fromText($link);

        if ($redirect === null) {
            return null;
        }

        $provider = preg_match(self::STATE_PATTERN, $redirect->state) === 1 ? session()->get(self::SESSION_KEY.".{$redirect->state}.provider") : null;

        return $this->complete(is_string($provider) ? $provider : '', $redirect->state, $redirect->code, $redirect->error);
    }

    /**
     * Get the pairing the administrator started and has not come back from, if it is recent enough to be finished.
     */
    public function awaiting(): ?PendingPairing
    {
        $started = session()->get(self::SESSION_KEY, []);

        $pending = collect(is_array($started) ? $started : [])->first(
            fn (mixed $entry): bool => is_array($entry)
                && is_string($entry['provider'] ?? null)
                && is_int($entry['started_at'] ?? null)
                && $entry['started_at'] >= now()->subMinutes(self::AWAITING_MINUTES)->getTimestamp()
        );

        return $pending === null
            ? null
            : new PendingPairing($pending['provider'], is_int($pending['connection'] ?? null) ? $pending['connection'] : null);
    }

    /**
     * Stop waiting for the pairings that were started, so that a return to any of them is refused.
     */
    public function abandon(): void
    {
        session()->forget(self::SESSION_KEY);
    }

    /**
     * Say in words that the pairing completed, as the account that was connected or reconnected.
     */
    public function completedNotice(PairingProgress $progress): string
    {
        $connection = $progress->connection ?? throw new LogicException('Only a completed pairing has a connection to report.');
        $names = ['provider' => $this->registry->displayName($connection->provider), 'username' => $connection->username];

        return $progress->reconnected
            ? __('Reconnected the :provider account :username.', $names)
            : __('Connected the :provider account :username.', $names);
    }

    /**
     * Read the error code a provider reported, which is only shown when it is a short lowercase identifier.
     */
    private function errorCode(string $error): string
    {
        return preg_match('/^[a-z_]{1,40}$/', $error) === 1 ? $error : 'unknown_error';
    }
}
