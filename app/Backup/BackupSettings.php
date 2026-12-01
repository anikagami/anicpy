<?php

namespace App\Backup;

use App\Enums\BackupSchedule;
use App\Models\Setting;
use DateTimeZone;
use Illuminate\Support\Facades\DB;

/**
 * The administrator's settings for how accounts are backed up, with the default of each.
 *
 * The timezone is the one backup times are read in and times are shown in, for every account that does not choose
 * its own. The default schedule and retention are what an account gets when it is first connected; each account
 * can then change its own, and changing the defaults later leaves existing accounts as they are. There is no default
 * time of day: every new account is given a random one (see BackupTimeAllocator). Until the administrator chooses
 * otherwise a new account keeps its latest 3 snapshots and never deletes by age; saving the number of snapshots empty
 * is a choice too, and keeps every snapshot indefinitely.
 *
 * Reporting how backups went to Anica is the administrator's choice and is off until it is turned on.
 *
 * A stored value that is no longer valid, for example a timezone name the system no longer knows, reads as the
 * default instead of breaking the screens that depend on it.
 */
final class BackupSettings
{
    private const TIMEZONE = 'timezone';

    private const DEFAULT_SCHEDULE = 'default_schedule';

    private const DEFAULT_KEEP_LAST = 'default_retention_keep_last';

    private const INITIAL_KEEP_LAST = 3;

    private const REPORT_STATUS_TO_ANICA = 'report_status_to_anica';

    private const DEFAULT_MAX_AGE_DAYS = 'default_retention_max_age_days';

    /**
     * @var array<string, mixed>|null
     */
    private ?array $values = null;

    /**
     * Get the timezone backup times are read in and times are shown in, unless an account has its own.
     */
    public function timezone(): string
    {
        $value = $this->value(self::TIMEZONE);

        return is_string($value) && in_array($value, DateTimeZone::listIdentifiers(), true)
            ? $value
            : (string) config('app.timezone');
    }

    /**
     * Get how often a newly connected account is backed up.
     */
    public function defaultSchedule(): BackupSchedule
    {
        $value = $this->value(self::DEFAULT_SCHEDULE);

        return is_string($value) ? (BackupSchedule::tryFrom($value) ?? BackupSchedule::Weekly) : BackupSchedule::Weekly;
    }

    /**
     * Get how many of the most recent snapshots a newly connected account keeps, or null to keep every one.
     *
     * Nothing stored yet gives 3, while a stored empty value is the administrator's choice to keep every snapshot.
     */
    public function defaultKeepLast(): ?int
    {
        if (! array_key_exists(self::DEFAULT_KEEP_LAST, $this->values())) {
            return self::INITIAL_KEEP_LAST;
        }

        $value = $this->value(self::DEFAULT_KEEP_LAST);

        return match (true) {
            $value === null => null,
            is_int($value) && $value >= 1 => $value,
            default => self::INITIAL_KEEP_LAST,
        };
    }

    /**
     * Get how many days a newly connected account keeps a snapshot, or null to keep it indefinitely.
     */
    public function defaultMaxAgeDays(): ?int
    {
        return $this->positiveInteger(self::DEFAULT_MAX_AGE_DAYS);
    }

    /**
     * Get whether the outcome of every backup of an Anica account is reported to Anica. It is off until turned on.
     */
    public function reportsStatusToAnica(): bool
    {
        return $this->value(self::REPORT_STATUS_TO_ANICA) === true;
    }

    /**
     * Store whether the outcome of every backup of an Anica account is reported to Anica.
     */
    public function saveReportsStatusToAnica(bool $enabled): void
    {
        Setting::query()->updateOrCreate(['key' => self::REPORT_STATUS_TO_ANICA], ['value' => $enabled]);

        $this->values = null;
    }

    /**
     * Store the settings.
     */
    public function save(string $timezone, BackupSchedule $schedule, ?int $keepLast, ?int $maxAgeDays): void
    {
        DB::transaction(function () use ($timezone, $schedule, $keepLast, $maxAgeDays): void {
            foreach ([
                self::TIMEZONE => $timezone,
                self::DEFAULT_SCHEDULE => $schedule->value,
                self::DEFAULT_KEEP_LAST => $keepLast,
                self::DEFAULT_MAX_AGE_DAYS => $maxAgeDays,
            ] as $key => $value) {
                Setting::query()->updateOrCreate(['key' => $key], ['value' => $value]);
            }
        });

        $this->values = null;
    }

    /**
     * Put every one of these settings back to its default.
     */
    public function reset(): void
    {
        Setting::query()->whereIn('key', [
            self::TIMEZONE,
            self::DEFAULT_SCHEDULE,
            self::DEFAULT_KEEP_LAST,
            self::DEFAULT_MAX_AGE_DAYS,
            self::REPORT_STATUS_TO_ANICA,
        ])->delete();

        $this->values = null;
    }

    private function positiveInteger(string $key): ?int
    {
        $value = $this->value($key);

        return is_int($value) && $value >= 1 ? $value : null;
    }

    private function value(string $key): mixed
    {
        return $this->values()[$key] ?? null;
    }

    /**
     * @return array<string, mixed>
     */
    private function values(): array
    {
        return $this->values ??= Setting::query()->pluck('value', 'key')->all();
    }
}
