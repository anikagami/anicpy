<?php

namespace App\Backup;

use App\Enums\BackupRunStatus;
use App\Enums\BackupTrigger;
use App\Enums\MediaType;
use App\Models\BackupRun;
use App\Models\Connection;
use Illuminate\Support\Facades\DB;

/**
 * Records the life of each synchronization attempt in the connection's history.
 *
 * Every attempt is a run of one list of the connection, whether or not it changes anything. A run that succeeds moves
 * the last successful sync of its list, and of the connection, forward; a run that finds nothing new changes nothing
 * else, and a run that fails changes nothing about the connection at all.
 */
final class RunRecorder
{
    /**
     * Record the start of a synchronization attempt of one kind of list.
     */
    public function start(Connection $connection, BackupTrigger $trigger, MediaType $type = MediaType::Anime): BackupRun
    {
        return $connection->backupRuns()->create([
            'media_type' => $type,
            'trigger' => $trigger,
            'status' => BackupRunStatus::Running,
            'started_at' => now(),
        ]);
    }

    /**
     * Complete a run that found the list unchanged.
     *
     * The run finishes with no changes and no snapshot and the last successful sync of its list, and of the
     * connection, moves to now. The list's versions, its last change and its archive are left exactly as they were.
     */
    public function completeUnchanged(Connection $connection, BackupRun $run): void
    {
        DB::transaction(function () use ($connection, $run): void {
            $finishedAt = now();

            $run->update([
                'status' => BackupRunStatus::Completed,
                'finished_at' => $finishedAt,
            ]);

            $connection->ensureList($run->media_type)->update(['last_synced_at' => $finishedAt]);
            $connection->update(['last_synced_at' => $finishedAt]);
        });
    }

    /**
     * Record that a run failed.
     *
     * Only the run changes: the last successful sync, the versions and the archive stay as they were, so a failed
     * attempt can never be mistaken for a backup. The message is stored and shown to the administrator, so
     * it must already be free of credentials, response bodies, paths and other sensitive data.
     */
    public function fail(BackupRun $run, string $message): void
    {
        $run->update([
            'status' => BackupRunStatus::Failed,
            'finished_at' => now(),
            'error' => $message,
        ]);
    }

    /**
     * Fail every run of the connection that is still marked as running.
     *
     * Only call this while holding the connection's backup lock: a run is created and finished by whoever holds it,
     * so a run still marked as running while nobody does belongs to a backup that died.
     *
     * @return int The number of runs failed.
     */
    public function failInterrupted(Connection $connection): int
    {
        return $connection->backupRuns()
            ->where('status', BackupRunStatus::Running)
            ->update([
                'status' => BackupRunStatus::Failed,
                'finished_at' => now(),
                'error' => 'The backup was interrupted before it finished, so nothing from it was stored.',
            ]);
    }
}
