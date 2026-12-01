<?php

namespace App\Events;

use App\Models\Connection;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * An account was authorized and its credentials were saved.
 *
 * The backup for the account is queued in response, so the event is only dispatched once the
 * transaction that saved the connection and its credentials has committed: a rolled-back pairing
 * never queues work for a connection that does not exist. A reconnected account keeps its history.
 */
class ConnectionPaired implements ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly Connection $connection,
        public readonly bool $reconnected = false,
    ) {}
}
