<?php

namespace App\Integrations\Pairing;

use App\Enums\DeviceAuthorizationState;
use App\Integrations\Contracts\DeviceOAuthProvider;
use App\Integrations\Data\DeviceAuthorizationGrant;
use App\Integrations\Data\DevicePollResult;
use App\Integrations\Data\ProviderCredentials;
use App\Integrations\Enums\DevicePollOutcome;
use App\Integrations\Exceptions\ProviderException;
use App\Integrations\ProviderRegistry;
use App\Models\Connection;
use App\Models\DeviceAuthorization;
use App\Models\ProviderConfiguration;
use Illuminate\Support\Facades\Cache;
use LogicException;

/**
 * Pairs accounts with providers that authorize by device code.
 *
 * The administrator starts a pairing, approves the displayed code in the provider's own browser page,
 * and the application collects the result by polling. Every pairing is a persisted session, so the
 * interval and expiry the provider dictates are enforced on the server no matter how many browsers
 * or processes ask.
 */
class DevicePairing
{
    /**
     * How many seconds a poll may hold its session's lock, which must outlast the provider requests it makes.
     */
    private const LOCK_SECONDS = 90;

    /**
     * How many seconds a slow-down response adds to the polling interval.
     */
    private const SLOW_DOWN_SECONDS = 5;

    public function __construct(
        private readonly ProviderRegistry $registry,
        private readonly PairedConnectionSaver $saver,
    ) {}

    /**
     * Ask the provider for a device code and persist it as a pending pairing session.
     *
     * A reconnect names the connection whose credentials may be replaced. The session remembers it, so an
     * approval can only ever attach credentials to that connection's own account. The first permitted poll
     * is one interval away, as the provider requires.
     *
     * @throws ProviderException When the provider does not pair by device code, refuses the request or
     *                           answers with details that cannot be shown safely.
     */
    public function start(string $provider, ?Connection $reconnecting = null): DeviceAuthorization
    {
        if ($reconnecting !== null && $reconnecting->provider !== $provider) {
            throw new ProviderException('The connection belongs to a different provider.');
        }

        $authentication = $this->registry->authentication($provider);

        if (! $authentication instanceof DeviceOAuthProvider) {
            throw new ProviderException("Provider [{$provider}] does not pair by device authorization.");
        }

        $grant = $authentication->requestDeviceAuthorization();

        $this->assertDisplayable($grant);

        $configuration = ProviderConfiguration::query()->where('provider', $provider)->first()
            ?? throw new ProviderException("Provider [{$provider}] has no shared configuration. Run the database migrations.");

        return DeviceAuthorization::query()->create([
            'provider_configuration_id' => $configuration->id,
            'connection_id' => $reconnecting?->id,
            'device_code' => $grant->deviceCode,
            'user_code' => $grant->userCode,
            'verification_uri' => $grant->verificationUri,
            'verification_uri_complete' => $grant->verificationUriComplete,
            'expires_at' => now()->addSeconds($grant->expiresIn),
            'polling_interval' => $grant->interval,
            'next_poll_at' => now()->addSeconds($grant->interval),
            'state' => DeviceAuthorizationState::Pending,
        ]);
    }

    /**
     * Check once whether the administrator has approved the session, if the provider allows it yet.
     *
     * The session's interval and expiry are enforced here, on the server, so that any number of browsers,
     * tabs or processes polling the same session cannot ask the provider more often than it permits:
     * a poll takes the session's lock, rereads it, and refuses to contact the provider before the next
     * permitted poll time or after the session expired. The next permitted time is claimed before the
     * provider is asked, so a request that times out cannot be followed by an early retry.
     */
    public function poll(DeviceAuthorization $authorization): PairingProgress
    {
        $lock = Cache::lock("device-authorization:{$authorization->id}", self::LOCK_SECONDS);

        if (! $lock->get()) {
            return $this->progressOf($authorization->fresh() ?? $authorization);
        }

        try {
            return $this->pollWhileLocked($authorization->id);
        } finally {
            $lock->release();
        }
    }

    /**
     * Discard a pairing session that is still waiting for approval.
     */
    public function cancel(DeviceAuthorization $authorization): void
    {
        DeviceAuthorization::query()
            ->whereKey($authorization->getKey())
            ->where('state', DeviceAuthorizationState::Pending)
            ->delete();
    }

    private function pollWhileLocked(int $id): PairingProgress
    {
        $authorization = DeviceAuthorization::query()->with(['providerConfiguration', 'connection'])->find($id);

        if ($authorization === null) {
            return new PairingProgress(DeviceAuthorizationState::Expired, message: 'The pairing session no longer exists.');
        }

        if ($authorization->state !== DeviceAuthorizationState::Pending) {
            return $this->progressOf($authorization);
        }

        if ($authorization->expires_at->lessThanOrEqualTo(now())) {
            return $this->end($authorization, DeviceAuthorizationState::Expired);
        }

        if ($authorization->next_poll_at !== null && $authorization->next_poll_at->greaterThan(now())) {
            return $this->progressOf($authorization);
        }

        $authorization->forceFill(['next_poll_at' => now()->addSeconds($authorization->polling_interval)])->save();

        $authentication = $this->registry->authentication($authorization->providerConfiguration->provider);

        if (! $authentication instanceof DeviceOAuthProvider) {
            throw new LogicException('A pairing session belongs to a provider that does not pair by device authorization.');
        }

        try {
            $result = $authentication->pollDeviceAuthorization($authorization->device_code);
        } catch (ProviderException $exception) {
            return new PairingProgress(DeviceAuthorizationState::Pending, $authorization->next_poll_at?->toImmutable(), $exception->getMessage());
        }

        return $this->applyOutcome($authorization, $result);
    }

    private function applyOutcome(DeviceAuthorization $authorization, DevicePollResult $result): PairingProgress
    {
        return match ($result->outcome) {
            DevicePollOutcome::Pending => $this->progressOf($authorization),
            DevicePollOutcome::SlowDown => $this->slowDown($authorization),
            DevicePollOutcome::Denied => $this->end($authorization, DeviceAuthorizationState::Denied),
            DevicePollOutcome::Expired => $this->end($authorization, DeviceAuthorizationState::Expired),
            DevicePollOutcome::Approved => $this->complete($authorization, $result->credentials ?? throw new LogicException('An approved poll carries credentials.')),
        };
    }

    /**
     * Turn an approval into a saved connection.
     *
     * The tokens are only useful for the account that approved, so the provider is asked who that is
     * before anything is saved. If that fails, the tokens are dropped and the session ends as failed.
     * Otherwise the connection, its encrypted credentials and the consumed session are written together,
     * and the account's first backup is requested only after that transaction commits. An account that is
     * already connected keeps its connection and history and receives the new credentials, which replace the old
     * ones without reading them, since an application key that changed makes them unreadable. A reconnect
     * only accepts the account it was started for: an approval for any other account is refused and saves
     * nothing, so no account's credentials can ever be attached to another account's history.
     */
    private function complete(DeviceAuthorization $authorization, ProviderCredentials $credentials): PairingProgress
    {
        try {
            $connection = $this->saver->save(
                $authorization->providerConfiguration->provider,
                $credentials,
                $authorization->connection,
                fn () => $authorization->forceFill(['state' => DeviceAuthorizationState::Completed])->save(),
            );
        } catch (ProviderException $exception) {
            return $this->end($authorization, DeviceAuthorizationState::Failed, $exception->getMessage());
        }

        return new PairingProgress(DeviceAuthorizationState::Completed, null, null, $connection, ! $connection->wasRecentlyCreated);
    }

    /**
     * Lengthen the interval for this and every later wait, starting with the wait that follows this poll.
     */
    private function slowDown(DeviceAuthorization $authorization): PairingProgress
    {
        $authorization->forceFill([
            'polling_interval' => $authorization->polling_interval + self::SLOW_DOWN_SECONDS,
            'next_poll_at' => now()->addSeconds($authorization->polling_interval + self::SLOW_DOWN_SECONDS),
        ])->save();

        return $this->progressOf($authorization);
    }

    private function end(DeviceAuthorization $authorization, DeviceAuthorizationState $state, ?string $message = null): PairingProgress
    {
        $authorization->forceFill(['state' => $state])->save();

        return new PairingProgress($state, $authorization->next_poll_at?->toImmutable(), $message);
    }

    private function progressOf(DeviceAuthorization $authorization): PairingProgress
    {
        return new PairingProgress($authorization->state, $authorization->next_poll_at?->toImmutable());
    }

    /**
     * Refuse verification links that are not plain web addresses, because they are shown to the
     * administrator as links and come from a remote response.
     *
     * @throws ProviderException
     */
    private function assertDisplayable(DeviceAuthorizationGrant $grant): void
    {
        foreach ([$grant->verificationUri, $grant->verificationUriComplete] as $uri) {
            if ($uri !== null && preg_match('#^https?://#i', $uri) !== 1) {
                throw new ProviderException('The provider returned a verification link that is not a web address.');
            }
        }
    }
}
