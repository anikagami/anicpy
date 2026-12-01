<?php

namespace App\Backup;

use App\Enums\SchedulerStatus;
use App\Models\Setting;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Tells whether the scheduler is running, from the moment it last ran.
 *
 * The scheduler records a beat every minute, as a scheduled task of its own (see routes/console.php), so a beat that
 * is missing for a few minutes means no scheduler is running and no backup is being queued, whatever else is up. The
 * moment is kept in the settings table, so every container sees it.
 *
 * A stale beat alone cannot tell a scheduler that stopped from a container that was switched off for a day and has
 * just been switched back on, and the second must not read as unhealthy before the scheduler had a chance to run. So
 * whoever looks at the status also records that they looked (see observe()). When nobody has looked for a few
 * minutes, the scheduler gets a fresh few minutes to report in, and the status is waiting until then. The same
 * holds before the very first beat, for example on a new installation.
 */
final class SchedulerHeartbeat
{
    /**
     * How long, in minutes, a beat counts as recent, and how long the scheduler gets to report in after nobody has
     * looked for that long. The scheduler beats every minute, so this allows for a few late ticks.
     */
    public const RECENT_MINUTES = 3;

    /**
     * How long, in seconds, a look is kept as it is before it is written down again.
     */
    private const SEEN_REFRESH_SECONDS = 30;

    private const BEAT_KEY = 'scheduler_last_beat_at';

    private const WATCH_KEY = 'scheduler_watch';

    /**
     * Record that the scheduler is running now.
     */
    public function beat(): void
    {
        Setting::query()->updateOrCreate(['key' => self::BEAT_KEY], ['value' => CarbonImmutable::now()->toIso8601String()]);
    }

    /**
     * Get when the scheduler last ran, or null when it has not run yet.
     */
    public function lastBeatAt(): ?CarbonImmutable
    {
        return $this->parse(Setting::query()->where('key', self::BEAT_KEY)->first()?->value);
    }

    /**
     * Record that someone is looking at the status now.
     *
     * Looks that follow each other closely are one stretch of watching. After a gap longer than a beat counts as
     * recent, a new stretch starts, which gives the scheduler a fresh chance to report in before it is called
     * unhealthy.
     */
    public function observe(): void
    {
        $now = CarbonImmutable::now();
        $watch = $this->watch();

        if ($watch === null || $watch['seen']->lessThan($now->subMinutes(self::RECENT_MINUTES))) {
            $this->writeWatch($now, $now);
        } elseif ($watch['seen']->lessThan($now->subSeconds(self::SEEN_REFRESH_SECONDS))) {
            $this->writeWatch($watch['since'], $now);
        }
    }

    /**
     * Get whether the scheduler is running, from how long ago it last ran.
     */
    public function status(): SchedulerStatus
    {
        $now = CarbonImmutable::now();
        $limit = $now->subMinutes(self::RECENT_MINUTES);
        $lastBeatAt = $this->lastBeatAt();

        if ($lastBeatAt !== null && $lastBeatAt->greaterThanOrEqualTo($limit)) {
            return SchedulerStatus::Healthy;
        }

        $watchedSince = $this->watch()['since'] ?? $now;

        return $watchedSince->greaterThanOrEqualTo($limit) ? SchedulerStatus::Waiting : SchedulerStatus::Unhealthy;
    }

    /**
     * Get the stretch of watching that is on record, or null when there is none that can be read.
     *
     * @return array{since: CarbonImmutable, seen: CarbonImmutable}|null
     */
    private function watch(): ?array
    {
        $value = Setting::query()->where('key', self::WATCH_KEY)->first()?->value;

        if (! is_array($value)) {
            return null;
        }

        $since = $this->parse($value['since'] ?? null);
        $seen = $this->parse($value['seen'] ?? null);

        return $since === null || $seen === null ? null : ['since' => $since, 'seen' => $seen];
    }

    private function writeWatch(CarbonImmutable $since, CarbonImmutable $seen): void
    {
        Setting::query()->updateOrCreate(['key' => self::WATCH_KEY], ['value' => ['since' => $since->toIso8601String(), 'seen' => $seen->toIso8601String()]]);
    }

    private function parse(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value)) {
            return null;
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }
}
