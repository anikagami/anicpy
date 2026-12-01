<?php

namespace App\Integrations\Pairing;

use App\Enums\ConnectionStatus;
use App\Models\Connection;
use App\Models\Credential;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Asks for a fresh authorization of the accounts that a replaced or removed provider app can no longer serve.
 *
 * Every OAuth app issues its tokens to its own client ID, so when the administrator changes the client ID of a
 * provider's app, or resets the app, the accounts authorized through the old one have to authorize again through the
 * new one. The provider would only say so the next time a token is renewed, which can be weeks away and shows up as a
 * backup that suddenly fails. Flagging the accounts at once puts them in the state the connections page already
 * explains, with a Reconnect button, and stops backups of them before they make a request that is certain to fail.
 *
 * Nothing that was backed up is touched. Only accounts that are connected are flagged, so one that was disconnected
 * stays disconnected and one that is already flagged stays as it is.
 */
class ConnectionReauthorizer
{
    /**
     * Get the accounts of the provider that are connected, and so are the ones a replaced app affects.
     *
     * @return Collection<int, Connection>
     */
    public function connectedAccounts(string $provider): Collection
    {
        return Connection::query()
            ->where('provider', $provider)
            ->where('status', ConnectionStatus::Connected)
            ->orderBy('username')
            ->get();
    }

    /**
     * Flag every connected account of the provider as needing a fresh authorization, and return how many there were.
     *
     * The refresh token is discarded with it, as when a provider rejects one, so that no retry or queued job can ever
     * present a token that the new app did not issue.
     */
    public function requireReauthorization(string $provider): int
    {
        return DB::transaction(function () use ($provider): int {
            $accounts = Connection::query()
                ->where('provider', $provider)
                ->where('status', ConnectionStatus::Connected)
                ->pluck('id');

            Credential::query()->whereIn('connection_id', $accounts)->update(['refresh_token' => null]);

            return Connection::query()
                ->whereIn('id', $accounts)
                ->where('status', ConnectionStatus::Connected)
                ->update(['status' => ConnectionStatus::ReauthorizationRequired]);
        });
    }
}
