<?php

namespace App\Integrations;

use App\Enums\ConnectionStatus;
use App\Integrations\Contracts\CredentialSupplier;
use App\Integrations\Contracts\RenewsCredentials;
use App\Integrations\Data\ProviderCredentials;
use App\Integrations\Exceptions\ProviderException;
use App\Integrations\Exceptions\ReauthorizationRequiredException;
use App\Models\Connection;
use App\Models\Credential;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Supplies a connection's stored credentials, renewing them when they are about to expire.
 *
 * The backup engine asks for credentials before every provider request and never inspects the
 * authentication type. Renewal can invalidate the credentials it replaces, so it is serialized per
 * connection with a shared lock: whoever waits for the lock rereads the credentials afterwards and uses
 * the pair the first caller stored instead of renewing a second time. The renewed pair is written to the
 * database before the lock is released.
 *
 * A provider can ask for credentials to be renewed well before they expire (see RenewsCredentials). That early
 * renewal is an attempt: when it fails with the credentials untouched and the access token still has time left, the
 * token is used as it is and the renewal is tried again at the next request.
 *
 * A refresh token that is rejected, or whose renewal ended in an unknown state, is never presented again:
 * the connection is flagged as needing reauthorization and the token is discarded.
 */
final class StoredCredentialSupplier implements CredentialSupplier
{
    /**
     * Credentials that expire within this many seconds must be renewed, so that a request never starts with a token
     * about to lapse, whatever lead the provider asks for.
     */
    private const MUST_RENEW_WITHIN_SECONDS = 300;

    /**
     * How long a renewal may hold the lock, which must outlast the provider request it makes.
     */
    private const LOCK_SECONDS = 60;

    /**
     * How long a caller waits for another renewal of the same connection to finish.
     */
    private const WAIT_SECONDS = 30;

    public function __construct(private readonly ProviderRegistry $registry) {}

    /**
     * Get credentials that are usable right now for the connection.
     *
     * @throws ReauthorizationRequiredException When the connection is disconnected or has no credentials,
     *                                          or its credentials expired and cannot be renewed.
     * @throws ProviderException When the credentials could not be renewed and are untouched.
     */
    public function usableCredentials(Connection $connection): ProviderCredentials
    {
        $credentials = $this->stored($connection);

        if (! $credentials->expiresWithin($this->renewalLead($connection))) {
            return $credentials;
        }

        return $this->renewed($connection);
    }

    /**
     * Get how many seconds before its expiry a connection's access token is renewed.
     */
    private function renewalLead(Connection $connection): int
    {
        if (! $this->registry->has($connection->provider)) {
            return self::MUST_RENEW_WITHIN_SECONDS;
        }

        $authentication = $this->registry->authentication($connection->provider);

        return $authentication instanceof RenewsCredentials
            ? max(self::MUST_RENEW_WITHIN_SECONDS, $authentication->renewBeforeExpirySeconds())
            : self::MUST_RENEW_WITHIN_SECONDS;
    }

    /**
     * Renew under the connection's lock, unless another caller already did while this one waited.
     *
     * @throws ProviderException
     */
    private function renewed(Connection $connection): ProviderCredentials
    {
        try {
            return Cache::lock("credentials:renew:{$connection->id}", self::LOCK_SECONDS)
                ->block(self::WAIT_SECONDS, fn (): ProviderCredentials => $this->renewWhileLocked($connection));
        } catch (LockTimeoutException) {
            throw new ProviderException('The credentials of this account are still being renewed. Try again shortly.');
        }
    }

    private function renewWhileLocked(Connection $connection): ProviderCredentials
    {
        $credentials = $this->stored($connection);

        if (! $credentials->expiresWithin($this->renewalLead($connection))) {
            return $credentials;
        }

        $authentication = $this->registry->authentication($connection->provider);

        try {
            if (! $authentication instanceof RenewsCredentials || $credentials->refreshToken === null) {
                throw new ReauthorizationRequiredException('The credentials of this account have expired and cannot be renewed.');
            }

            $renewed = $authentication->renew($credentials);
        } catch (ReauthorizationRequiredException $exception) {
            $this->requireReauthorization($connection);

            throw $exception;
        } catch (ProviderException $exception) {
            if ($credentials->expiresWithin(self::MUST_RENEW_WITHIN_SECONDS)) {
                throw $exception;
            }

            report($exception);

            return $credentials;
        }

        try {
            retry(3, fn () => $this->persist($connection, $renewed), 100);
        } catch (Throwable $exception) {
            report($exception);
            $this->requireReauthorization($connection);

            throw new ReauthorizationRequiredException('The renewed credentials could not be saved, so the previous ones can no longer be used. Authorize the account again.');
        }

        return $renewed;
    }

    /**
     * Mark the connection as needing a fresh authorization and discard its refresh token.
     *
     * Presenting a consumed refresh token again revokes the whole token chain, so a token that was rejected,
     * or whose fate is unknown, must never be sent a second time. Clearing it, and refusing a flagged
     * connection before any request, keeps queued jobs, retries and other processes from replaying it.
     * Marking is best effort: if even that fails, the failure is reported so it is not silent.
     */
    private function requireReauthorization(Connection $connection): void
    {
        try {
            DB::transaction(function () use ($connection): void {
                Connection::query()
                    ->whereKey($connection->id)
                    ->where('status', ConnectionStatus::Connected)
                    ->update(['status' => ConnectionStatus::ReauthorizationRequired]);

                Credential::query()->where('connection_id', $connection->id)->update(['refresh_token' => null]);
            });

            $connection->refresh();
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * Read the connection's credentials as they are stored now, never from a model that may be stale.
     *
     * @throws ReauthorizationRequiredException When the account is disconnected or has no credentials, or they cannot
     *                                          be decrypted any more because the application key is not the one that encrypted them.
     */
    private function stored(Connection $connection): ProviderCredentials
    {
        $current = Connection::query()->with('credential')->find($connection->id);

        if ($current === null || $current->status === ConnectionStatus::Disconnected) {
            throw new ReauthorizationRequiredException('This account is disconnected.');
        }

        if ($current->status === ConnectionStatus::ReauthorizationRequired) {
            throw new ReauthorizationRequiredException('This account must be authorized again before it can be used.');
        }

        $credential = $current->credential
            ?? throw new ReauthorizationRequiredException('This account has no stored credentials.');

        try {
            return new ProviderCredentials(
                $credential->token,
                $credential->refresh_token,
                $credential->expires_at?->toImmutable(),
                $credential->scopes === null ? null : array_values($credential->scopes),
                $credential->metadata ?? [],
            );
        } catch (DecryptException) {
            throw new ReauthorizationRequiredException('The stored credentials of this account can no longer be read, which happens when the application key changes. Authorize the account again.');
        }
    }

    /**
     * Store the renewed token pair and its expiry in one transaction.
     */
    private function persist(Connection $connection, ProviderCredentials $renewed): void
    {
        DB::transaction(function () use ($connection, $renewed): void {
            Credential::query()->where('connection_id', $connection->id)->firstOrFail()->update([
                'token' => $renewed->token,
                'refresh_token' => $renewed->refreshToken,
                'expires_at' => $renewed->expiresAt,
                'scopes' => $renewed->scopes,
            ]);
        });
    }
}
