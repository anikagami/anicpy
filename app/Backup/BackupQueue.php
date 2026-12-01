<?php

namespace App\Backup;

use App\Enums\BackupTrigger;
use App\Enums\MediaType;
use App\Jobs\RunBackup;
use App\Models\Connection;

/**
 * Queues the backups of a connection, one for each list it backs up.
 *
 * Every way a backup is requested, the scheduler, `backup:run`, the pages and the first backup after an account is
 * authorized, goes through here, so that they all treat the lists of an account the same way: each list is its own job
 * with its own run, its own time to finish and its own failure, and the jobs of one connection are served one at a
 * time by its backup lock, so the provider is never asked for two lists at once.
 */
final class BackupQueue
{
    public function __construct(private readonly ManualBackupLimit $limit) {}

    /**
     * Queue a backup of each list the connection backs up.
     *
     * @param  bool  $limited  Whether the backups are requested by hand, which skips the lists that were backed up too
     *                         recently (see ManualBackupLimit).
     * @return int The number of backups queued.
     */
    public function dispatch(Connection $connection, BackupTrigger $trigger, bool $limited = false): int
    {
        $queued = 0;

        foreach ($connection->enabledMediaTypes() as $type) {
            if ($limited && $this->limit->availableAt($connection, $type) !== null) {
                continue;
            }

            RunBackup::dispatch($connection, $trigger, $limited, $type);
            $queued++;
        }

        return $queued;
    }

    /**
     * Queue a backup of one list, as when it has just been switched on and has nothing stored yet.
     *
     * @param  bool  $limited  Whether to skip the list when it was backed up too recently (see ManualBackupLimit).
     * @return bool Whether a backup was queued.
     */
    public function dispatchList(Connection $connection, BackupTrigger $trigger, MediaType $type, bool $limited = false): bool
    {
        if ($limited && $this->limit->availableAt($connection, $type) !== null) {
            return false;
        }

        RunBackup::dispatch($connection, $trigger, $limited, $type);

        return true;
    }
}
