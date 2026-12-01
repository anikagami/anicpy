<?php

namespace App\Jobs;

use App\Backup\BackupInProgressException;
use App\Backup\BackupService;
use App\Backup\ManualBackupLimit;
use App\Enums\BackupTrigger;
use App\Enums\MediaType;
use App\Models\Connection;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\DeleteWhenMissingModels;
use Illuminate\Queue\Attributes\MaxExceptions;
use Illuminate\Queue\Attributes\RetryFor;
use Illuminate\Queue\Attributes\Timeout;

/**
 * Backs up one list of a connection from the queue, so that a backup finishes whether or not a browser is open.
 *
 * A connection that backs up more than one kind of list has a job for each, so that each has its own time to finish and
 * its own failure, and they are served one after the other (see BackupQueue).
 *
 * This is the one way a backup is requested: a manual request, the scheduler and the first backup after pairing all
 * dispatch it, and it hands the work to BackupService, which serializes backups per connection with a shared lock.
 * A backup of the connection that is already running makes this job wait its turn instead of failing, so every
 * request is eventually served, one at a time and in isolation from other connections.
 *
 * Failures of the backup itself are recorded as a failed run and never thrown, so a failed backup is not retried:
 * the next scheduled or manual request is the retry. Only a job that could not even start is retried, a few times.
 * Credentials are read when the backup runs, never from the queued payload, so a retry or a late job can never
 * replay a token that has been rotated since, and a connection that was disconnected or must be authorized again
 * is skipped before any request is made to the provider, and so is a list that has been switched off since the job
 * was queued.
 *
 * A request made by hand is limited per list of an account: one every 24 hours after a success, and one every 5
 * minutes after a failure (see ManualBackupLimit). The page and the command refuse a request that is too soon, and the job checks again when it runs, so that two requests queued together cannot
 * both be served. A job that is not limited, such as the scheduler's or the first backup after pairing, always runs.
 *
 * The timeout is shorter than the queue's retry_after, so a slow backup is never handed to a second worker while
 * the first still runs, and shorter than the backup lock's lease, so the lock outlives the job that holds it.
 */
#[DeleteWhenMissingModels]
#[MaxExceptions(3)]
#[RetryFor(minutes: 30)]
#[Timeout(300)]
class RunBackup implements ShouldQueue
{
    use Queueable;

    /**
     * How long a job waits before trying again when a backup of its connection is already running, in seconds.
     */
    public const BUSY_RELEASE_SECONDS = 30;

    public function __construct(
        public readonly Connection $account,
        public readonly BackupTrigger $trigger,
        public readonly bool $limited = false,
        public readonly MediaType $mediaType = MediaType::Anime,
    ) {}

    /**
     * Execute the job.
     */
    public function handle(BackupService $backups, ManualBackupLimit $limit): void
    {
        $account = $this->account->fresh();

        if (! $account?->isConnected()) {
            return;
        }

        if (! $account->backsUp($this->mediaType)) {
            return;
        }

        if ($this->limited && $limit->availableAt($account, $this->mediaType) !== null) {
            return;
        }

        try {
            $backups->run($this->account, $this->trigger, $this->mediaType);
        } catch (BackupInProgressException) {
            $this->release(self::BUSY_RELEASE_SECONDS);
        }
    }
}
