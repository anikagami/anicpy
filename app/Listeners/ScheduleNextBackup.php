<?php

namespace App\Listeners;

use App\Backup\NextBackupCalculator;
use App\Events\ConnectionPaired;

/**
 * Puts an account on its backup schedule as soon as it is authorized.
 *
 * A new account starts on the default schedule. A reconnected account keeps the schedule it had, which was suspended
 * when it was disconnected. Either way the account is backed up right now, so the schedule counts from now.
 */
class ScheduleNextBackup
{
    public function __construct(private readonly NextBackupCalculator $calculator) {}

    /**
     * Handle the event.
     */
    public function handle(ConnectionPaired $event): void
    {
        $this->calculator->rescheduleFromNow($event->connection);
    }
}
