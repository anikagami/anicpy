<?php

namespace App\Integrations\Pairing;

use App\Enums\ConnectionStatus;
use App\Enums\DeviceAuthorizationState;
use App\Models\Connection;
use App\Models\DeviceAuthorization;
use Illuminate\Support\Facades\DB;

/**
 * Stops using an account without losing what was backed up.
 *
 * Disconnecting deletes the stored credentials, so no later request, queued job or retry can be
 * authenticated for the account, and clears the next backup time so the scheduler skips it. The
 * connection row keeps its lists, snapshots and run history readable, and it can be reconnected later.
 * The provider is not contacted: the authorization on the provider's side is not revoked.
 */
class ConnectionDisconnector
{
    /**
     * Disconnect the connection, which does nothing further if it is already disconnected.
     */
    public function disconnect(Connection $connection): void
    {
        DB::transaction(function () use ($connection): void {
            $connection->credential()->delete();

            DeviceAuthorization::query()
                ->where('connection_id', $connection->id)
                ->where('state', DeviceAuthorizationState::Pending)
                ->delete();

            $connection->forceFill(['status' => ConnectionStatus::Disconnected, 'next_backup_at' => null])->save();
        });

        $connection->unsetRelation('credential');
    }
}
