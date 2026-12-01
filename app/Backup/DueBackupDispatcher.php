<?php

namespace App\Backup;

use App\Enums\BackupSchedule;
use App\Enums\BackupTrigger;
use App\Models\Connection;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Queues a backup of every list of every connected account whose next scheduled backup is due.
 *
 * Each due occurrence is queued exactly once, however many scheduler ticks, processes or machines look at it. A
 * connection's next due time is the claim on its next occurrence: queuing a backup moves it forward in the same
 * database transaction, and only while it still holds the value that was read. Whoever moves it queues the backup, and
 * whoever finds it already moved does nothing. Because the job is queued inside that transaction, a failure to queue
 * rolls the claim back, so the occurrence is tried again on the next tick instead of being lost.
 *
 * An account that was not looked at while it was due, because the scheduler was not running, is backed up once when it
 * is next seen, not once for every occurrence it missed.
 */
final class DueBackupDispatcher
{
    public function __construct(
        private readonly NextBackupCalculator $calculator,
        private readonly BackupQueue $queue,
    ) {}

    /**
     * Queue a backup for every due connection and return how many were queued.
     */
    public function dispatchDue(): int
    {
        $now = CarbonImmutable::now();
        $queued = 0;

        $due = Connection::query()
            ->connected()
            ->where('schedule', '!=', BackupSchedule::Manual)
            ->whereNotNull('next_backup_at')
            ->where('next_backup_at', '<=', $now)
            ->lazyById();

        foreach ($due as $connection) {
            $queued += $this->queueIfStillDue($connection, $now) ? 1 : 0;
        }

        return $queued;
    }

    /**
     * Claim the connection's due occurrence and queue its backup, unless another tick already claimed it.
     *
     * The connection is the one as it was read: if its due time has moved since, or it is no longer connected,
     * nothing is queued.
     */
    public function queueIfStillDue(Connection $connection, CarbonImmutable $now): bool
    {
        $due = $connection->next_backup_at;

        if ($due === null) {
            return false;
        }

        $next = $this->calculator->following($connection, $due, $now);

        return DB::transaction(function () use ($connection, $due, $next): bool {
            $claimed = Connection::query()
                ->whereKey($connection->id)
                ->connected()
                ->where('next_backup_at', $due)
                ->update(['next_backup_at' => $next]);

            if ($claimed !== 1) {
                return false;
            }

            $this->queue->dispatch($connection, BackupTrigger::Scheduled);

            return true;
        });
    }
}
