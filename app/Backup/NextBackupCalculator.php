<?php

namespace App\Backup;

use App\Models\Connection;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeZone;

/**
 * Works out when a connection's next scheduled backup is due.
 *
 * A schedule is a fixed number of days between backups (see BackupSchedule), each one at the connection's configured
 * time of day in its timezone. The time of day is kept across a change of daylight saving time, so a backup at 03:00
 * stays at 03:00 local time. A connection stores a time of day and no weekday or date: the day comes from when the
 * schedule started counting.
 *
 * The first scheduled backup is a full interval after the moment the schedule starts counting from, and every later
 * one a full interval after the occurrence before it. A new account has just been backed up when it is paired, so it
 * is not backed up again the next night. A manual schedule has no due time.
 *
 * A due time is always strictly after the moment it is calculated from, and an occurrence that was missed, because the
 * scheduler was not running, is not made up: the next due time is the first one after now. The times are returned in UTC,
 * which is how they are stored.
 */
final class NextBackupCalculator
{
    public function __construct(private readonly BackupSettings $settings) {}

    /**
     * Get the first due time of a schedule that counts from a moment, or null when the schedule is manual.
     *
     * The moment is normally that of the last backup. When counting from it gives a time that has already passed, the
     * account is overdue and is backed up at the next occurrence of its time of day instead of all at once.
     */
    public function firstDue(Connection $connection, CarbonInterface $anchor, CarbonInterface $now): ?CarbonImmutable
    {
        $days = $connection->schedule->intervalDays();

        if ($days === null) {
            return null;
        }

        $timezone = $this->timezone($connection);
        $due = $this->atBackupTime($connection, CarbonImmutable::instance($anchor)->setTimezone($timezone)->addDays($days));

        if ($due->greaterThan($now)) {
            return $due->utc();
        }

        $today = $this->atBackupTime($connection, CarbonImmutable::instance($now)->setTimezone($timezone));

        return ($today->greaterThan($now) ? $today : $this->atBackupTime($connection, $today->addDay()))->utc();
    }

    /**
     * Get the due time that follows one that has just been claimed, strictly after now.
     *
     * It counts from the claimed occurrence, not from when the backup actually ran, so that a backup keeps its day
     * and time however late it started.
     */
    public function following(Connection $connection, CarbonInterface $due, CarbonInterface $now): ?CarbonImmutable
    {
        $days = $connection->schedule->intervalDays();

        if ($days === null) {
            return null;
        }

        $next = CarbonImmutable::instance($due)->setTimezone($this->timezone($connection));

        do {
            $next = $this->atBackupTime($connection, $next->addDays($days));
        } while ($next->lessThanOrEqualTo($now));

        return $next->utc();
    }

    /**
     * Set the due time of a connection that was given a new schedule, time or timezone.
     *
     * The schedule counts from the last successful backup, or from now when there was none, so changing the time
     * does not push the next backup out by a whole interval. An account that is not connected has no due time, so
     * the scheduler never reaches for it.
     */
    public function reschedule(Connection $connection): void
    {
        $this->schedule($connection, $connection->last_synced_at ?? now());
    }

    /**
     * Set the due time of a connection that is being backed up right now, as when it is paired or reconnected.
     *
     * The schedule counts from now, whenever the account was last backed up.
     */
    public function rescheduleFromNow(Connection $connection): void
    {
        $this->schedule($connection, now());
    }

    private function schedule(Connection $connection, CarbonInterface $anchor): void
    {
        $connection->forceFill([
            'next_backup_at' => $connection->isConnected() ? $this->firstDue($connection, $anchor, now()) : null,
        ])->save();
    }

    /**
     * Get the timezone the connection's backup time is read in: its own, or the administrator's.
     */
    public function timezone(Connection $connection): DateTimeZone
    {
        return $this->timezoneNamed($connection->schedule_timezone);
    }

    /**
     * Get the timezone with the given name, or the administrator's when there is no name or it is not a known one.
     */
    public function timezoneNamed(?string $name): DateTimeZone
    {
        return new DateTimeZone(
            $name !== null && in_array($name, DateTimeZone::listIdentifiers(), true) ? $name : $this->settings->timezone(),
        );
    }

    /**
     * Put a local day at the connection's configured time of day.
     */
    private function atBackupTime(Connection $connection, CarbonImmutable $day): CarbonImmutable
    {
        [$hour, $minute] = array_map(intval(...), explode(':', $connection->schedule_time));

        return $day->setTime($hour, $minute);
    }
}
