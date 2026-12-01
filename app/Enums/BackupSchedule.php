<?php

namespace App\Enums;

/**
 * How often an account is backed up on its own.
 *
 * No schedule is more frequent than weekly. A list changes slowly and, at worst, a week's progress is lost, while a
 * more frequent schedule across many installations would put needless load on the providers' APIs.
 */
enum BackupSchedule: string
{
    case Manual = 'manual';
    case Weekly = 'weekly';
    case EveryTwoWeeks = 'every_2_weeks';
    case Monthly = 'monthly';

    /**
     * Get the schedule as shown to the administrator.
     */
    public function label(): string
    {
        return match ($this) {
            self::Manual => __('Manual only'),
            self::Weekly => __('Weekly'),
            self::EveryTwoWeeks => __('Every two weeks'),
            self::Monthly => __('Monthly (every 30 days)'),
        };
    }

    /**
     * Get the number of days between two scheduled backups, or null when backups are only made by hand.
     *
     * A month is a fixed 30 days counted from the previous backup, not a day of the calendar, so that accounts
     * do not pile up on the same dates.
     */
    public function intervalDays(): ?int
    {
        return match ($this) {
            self::Manual => null,
            self::Weekly => 7,
            self::EveryTwoWeeks => 14,
            self::Monthly => 30,
        };
    }
}
