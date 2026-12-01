<?php

namespace App\Backup;

use App\Enums\BackupSchedule;
use App\Models\Connection;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Support\Collection;

/**
 * Chooses the time of day an account is backed up at, so that backups are spread out instead of piling up.
 *
 * Most administrators never change the default. If it were the same for everyone, every installation would ask a
 * provider for complete lists at the same moment, so a new account gets a random time of day instead. Accounts of
 * one provider are also kept apart from each other, in a clock common to all of them (UTC), whatever timezone each
 * is read in:
 *
 * - a random time is at least 30 minutes away from every other account of the provider that is on a schedule, and
 *   when the day is so crowded that no such time is left the roomiest one is taken;
 * - a time chosen by hand is at least 10 minutes away from them.
 *
 * Only the time of day is compared, not the weekday, which is simple and a little stricter than needed. Accounts of
 * other providers and accounts that are only backed up by hand do not count. An account that is disconnected does,
 * because it keeps its time for when it is reconnected.
 */
final class BackupTimeAllocator
{
    /**
     * How far apart in minutes a random time is kept from the other accounts of its provider.
     */
    public const RANDOM_GAP_MINUTES = 30;

    /**
     * How far apart in minutes a time chosen by hand must be from the other accounts of its provider.
     */
    public const MINIMUM_GAP_MINUTES = 10;

    private const MINUTES_IN_DAY = 24 * 60;

    public function __construct(private readonly NextBackupCalculator $calculator) {}

    /**
     * Pick a random time of day, as HH:MM in the administrator's timezone, for a new account of the provider.
     */
    public function randomFor(string $provider): string
    {
        $offset = $this->offsetMinutes($this->calculator->timezoneNamed(null));
        $taken = $this->others($provider)->map($this->utcMinuteOf(...))->all();

        $roomy = [];
        $roomiest = [];
        $roomiestClearance = -1;

        for ($local = 0; $local < self::MINUTES_IN_DAY; $local++) {
            $clearance = $this->clearance($this->toUtcMinute($local, $offset), $taken);

            if ($clearance >= self::RANDOM_GAP_MINUTES) {
                $roomy[] = $local;
            }

            if ($clearance > $roomiestClearance) {
                $roomiestClearance = $clearance;
                $roomiest = [$local];
            } elseif ($clearance === $roomiestClearance) {
                $roomiest[] = $local;
            }
        }

        $pool = $roomy !== [] ? $roomy : $roomiest;
        $minute = $pool[random_int(0, count($pool) - 1)];

        return sprintf('%02d:%02d', intdiv($minute, 60), $minute % 60);
    }

    /**
     * Get the account of the same provider that a time chosen by hand is too close to, if there is one.
     *
     * The time is read in the timezone given, or in the administrator's when none is. When several accounts are too
     * close, the nearest is returned. The account itself is not compared with.
     */
    public function conflictFor(Connection $connection, string $time, ?string $timezone): ?Connection
    {
        $offset = $this->offsetMinutes($this->calculator->timezoneNamed($timezone));
        $utc = $this->toUtcMinute($this->minutesOfDay($time), $offset);

        $conflict = null;
        $nearest = self::MINIMUM_GAP_MINUTES;

        foreach ($this->others($connection->provider)->reject(fn (Connection $other): bool => $other->is($connection)) as $other) {
            $distance = $this->clearance($utc, [$this->utcMinuteOf($other)]);

            if ($distance < $nearest) {
                $nearest = $distance;
                $conflict = $other;
            }
        }

        return $conflict;
    }

    /**
     * Get the accounts of the provider whose time counts: those that are on a schedule.
     *
     * @return Collection<int, Connection>
     */
    private function others(string $provider): Collection
    {
        return Connection::query()
            ->where('provider', $provider)
            ->where('schedule', '!=', BackupSchedule::Manual)
            ->get();
    }

    /**
     * Get the time of day of a connection on the common clock, in minutes after midnight UTC.
     */
    private function utcMinuteOf(Connection $connection): int
    {
        return $this->toUtcMinute($this->minutesOfDay($connection->schedule_time), $this->offsetMinutes($this->calculator->timezone($connection)));
    }

    /**
     * Get a time of day given as HH:MM in minutes after midnight.
     */
    private function minutesOfDay(string $time): int
    {
        [$hour, $minute] = array_map(intval(...), explode(':', $time));

        return $hour * 60 + $minute;
    }

    /**
     * Get how many minutes a timezone is ahead of UTC today.
     */
    private function offsetMinutes(DateTimeZone $timezone): int
    {
        return CarbonImmutable::now($timezone)->utcOffset();
    }

    /**
     * Convert a time of day, in minutes after midnight in a timezone, to minutes after midnight UTC.
     */
    private function toUtcMinute(int $localMinute, int $offsetMinutes): int
    {
        return (($localMinute - $offsetMinutes) % self::MINUTES_IN_DAY + self::MINUTES_IN_DAY) % self::MINUTES_IN_DAY;
    }

    /**
     * Get how many minutes a time is from the nearest of the taken ones, going round midnight.
     *
     * @param  array<int, int>  $taken
     */
    private function clearance(int $utcMinute, array $taken): int
    {
        $nearest = self::MINUTES_IN_DAY;

        foreach ($taken as $other) {
            $distance = abs($utcMinute - $other);
            $nearest = min($nearest, $distance, self::MINUTES_IN_DAY - $distance);
        }

        return $nearest;
    }
}
