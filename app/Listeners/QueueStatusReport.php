<?php

namespace App\Listeners;

use App\Backup\BackupSettings;
use App\Enums\BackupRunStatus;
use App\Events\BackupFinished;
use App\Integrations\Anica\AnicaSettings;
use App\Jobs\ReportBackupStatus;

/**
 * Queues the report of how a backup of an Anica account went, when the administrator opted in to reporting.
 *
 * Nothing is queued while reporting is off, so an installation that never opted in never contacts Anica for this.
 * The report is queued, not sent here, so that a slow or unreachable Anica can never delay or fail a backup.
 */
class QueueStatusReport
{
    public function __construct(private readonly BackupSettings $settings) {}

    /**
     * Handle the event.
     */
    public function handle(BackupFinished $event): void
    {
        if ($event->connection->provider !== AnicaSettings::PROVIDER || ! $this->settings->reportsStatusToAnica()) {
            return;
        }

        ReportBackupStatus::dispatch($event->connection, $event->run->status === BackupRunStatus::Completed, $event->connection->schedule);
    }
}
