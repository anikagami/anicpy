<?php

namespace App\Integrations\Pairing;

use App\Backup\BackupSettings;
use App\Backup\BackupTimeAllocator;
use App\Enums\ConnectionStatus;
use App\Events\ConnectionPaired;
use App\Integrations\Data\ProviderCredentials;
use App\Integrations\Exceptions\ProviderException;
use App\Integrations\ProviderRegistry;
use App\Models\Connection;
use App\Models\Credential;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Turns credentials that an administrator approved into a saved connection, whichever way they were obtained.
 *
 * The tokens are only useful for the account that approved, so the provider is asked who that is before anything is
 * saved. Then the connection, its encrypted credentials and whatever the caller changes alongside are written
 * together, and the account's first backup is requested only after that transaction commits. An account that is
 * already connected keeps its connection and history and receives the new credentials, which replace the old ones
 * without reading them, since an application key that changed makes them unreadable. A reconnect only accepts the
 * account it was started for: an approval for any other account is refused and saves nothing, so no account's
 * credentials can ever be attached to another account's history.
 */
class PairedConnectionSaver
{
    public function __construct(
        private readonly ProviderRegistry $registry,
        private readonly BackupSettings $settings,
        private readonly BackupTimeAllocator $times,
    ) {}

    /**
     * Save the connection and its credentials.
     *
     * @param  Closure(): mixed|null  $alongside  Runs in the same transaction, for state that must change with the connection. Its result is ignored.
     *
     * @throws ProviderException When the provider cannot say who the account is, or the approval was for another account
     *                           than the one being reconnected. The message is safe to show.
     */
    public function save(string $provider, ProviderCredentials $credentials, ?Connection $reconnecting = null, ?Closure $alongside = null): Connection
    {
        try {
            $account = $this->registry->retrieval($provider)->fetchAccount($credentials);
        } catch (ProviderException $exception) {
            throw new ProviderException("The approval could not be completed: {$exception->getMessage()}", previous: $exception);
        }

        if ($reconnecting !== null && $reconnecting->provider_user_id !== $account->id) {
            throw new ProviderException("The approval was for a different account ({$account->username}) than the one being reconnected ({$reconnecting->username}).");
        }

        $authenticationType = $this->registry->authenticationType($provider);

        return DB::transaction(function () use ($provider, $credentials, $account, $authenticationType, $alongside): Connection {
            $connection = Connection::query()->createOrFirst(
                ['provider' => $provider, 'provider_user_id' => $account->id],
                [
                    'username' => $account->username,
                    'status' => ConnectionStatus::Connected,
                    'schedule' => $this->settings->defaultSchedule(),
                    'schedule_time' => $this->times->randomFor($provider),
                    'retention_keep_last' => $this->settings->defaultKeepLast(),
                    'retention_max_age_days' => $this->settings->defaultMaxAgeDays(),
                ],
            );

            $reconnected = ! $connection->wasRecentlyCreated;

            if ($reconnected) {
                $connection->forceFill(['username' => $account->username, 'status' => ConnectionStatus::Connected])->save();
            }

            Credential::query()->where('connection_id', $connection->id)->delete();

            Credential::query()->create([
                'connection_id' => $connection->id,
                'authentication_type' => $authenticationType,
                'token' => $credentials->token,
                'refresh_token' => $credentials->refreshToken,
                'expires_at' => $credentials->expiresAt,
                'scopes' => $credentials->scopes,
                'metadata' => $credentials->metadata === [] ? null : $credentials->metadata,
            ]);

            if ($alongside !== null) {
                $alongside();
            }

            ConnectionPaired::dispatch($connection, $reconnected);

            return $connection;
        });
    }
}
