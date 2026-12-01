<?php

namespace App\Jobs;

use App\Backup\BackupSettings;
use App\Enums\BackupSchedule;
use App\Integrations\Anica\AnicaSettings;
use App\Integrations\Anica\AnicaStatusReporter;
use App\Integrations\Anica\StatusReportDelayed;
use App\Models\Connection;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\DeleteWhenMissingModels;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Support\Facades\Log;

/**
 * Tells Anica how the latest backup of an account went and how often the account is backed up.
 *
 * Reporting is best effort and never part of a backup: it runs from the queue after the backup ended, and whatever
 * goes wrong with it is never an error of the backup. A report that Anica did not get because it could not be reached,
 * was busy or failed is tried again a few times, after a growing wait or the one Anica asks for, and is then dropped
 * quietly. A report Anica refuses outright, for example because the account has to be authorized again, is dropped
 * at once, as a retry cannot change the answer.
 *
 * Whether reporting is still on is checked when the job runs, so turning it off also stops what is already queued.
 */
#[DeleteWhenMissingModels]
#[Timeout(60)]
#[Tries(6)]
class ReportBackupStatus implements ShouldQueue
{
    use Queueable;

    /**
     * How many times a report is tried in all before it is dropped.
     */
    public const MAX_ATTEMPTS = 4;

    /**
     * How long to wait before each new try, in seconds, when Anica does not say how long.
     *
     * @var list<int>
     */
    public const BACKOFF_SECONDS = [30, 120, 600];

    public function __construct(
        public readonly Connection $account,
        public readonly bool $succeeded,
        public readonly BackupSchedule $schedule,
    ) {}

    /**
     * Execute the job.
     */
    public function handle(AnicaStatusReporter $reporter, BackupSettings $settings): void
    {
        $account = $this->account->fresh();

        if ($account === null || ! $account->isConnected() || $account->provider !== AnicaSettings::PROVIDER || ! $settings->reportsStatusToAnica()) {
            return;
        }

        try {
            $reporter->report($account, $this->succeeded, $this->schedule);
        } catch (StatusReportDelayed $delayed) {
            if ($this->attempts() >= self::MAX_ATTEMPTS) {
                Log::warning('Dropped a backup status report that Anica did not accept in time.', ['connection' => $account->uuid]);

                return;
            }

            $this->release($delayed->retryAfter ?? self::BACKOFF_SECONDS[$this->attempts() - 1]);
        }
    }
}
