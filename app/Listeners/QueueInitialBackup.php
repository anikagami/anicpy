<?php

namespace App\Listeners;

use App\Backup\BackupQueue;
use App\Enums\BackupTrigger;
use App\Events\ConnectionPaired;

/**
 * Queues the first backup of an account, of each list it backs up, as soon as it is authorized.
 *
 * The event is only dispatched after the transaction that saved the connection and its credentials has committed,
 * so the job always finds the connection. A reconnected account is backed up again too, which records what changed
 * while it was disconnected. The job takes the same per-connection lock as every other backup.
 */
class QueueInitialBackup
{
    public function __construct(private readonly BackupQueue $queue) {}

    /**
     * Handle the event.
     */
    public function handle(ConnectionPaired $event): void
    {
        $this->queue->dispatch($event->connection, BackupTrigger::Manual);
    }
}
