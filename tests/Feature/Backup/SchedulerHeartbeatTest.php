<?php

use App\Backup\SchedulerHeartbeat;
use App\Enums\SchedulerStatus;
use App\Models\Setting;
use Carbon\CarbonImmutable;

/**
 * Look at the status once a minute from one moment to another, the way an open dashboard keeps doing.
 */
function watchSchedulerFrom(string $from, string $until): void
{
    $heartbeat = new SchedulerHeartbeat;

    for ($at = CarbonImmutable::parse($from); $at->lessThanOrEqualTo($until); $at = $at->addMinute()) {
        test()->travelTo($at);
        $heartbeat->observe();
    }
}

test('is waiting until the scheduler has run once', function () {
    $heartbeat = new SchedulerHeartbeat;

    expect($heartbeat->lastBeatAt())->toBeNull()
        ->and($heartbeat->status())->toBe(SchedulerStatus::Waiting);
});

test('records when the scheduler ran, replacing the previous beat', function () {
    $heartbeat = new SchedulerHeartbeat;

    $this->travelTo('2026-11-27 03:00:00');
    $heartbeat->beat();
    $this->travelTo('2026-11-27 03:01:00');
    $heartbeat->beat();

    expect($heartbeat->lastBeatAt()->toDateTimeString())->toBe('2026-11-27 03:01:00')
        ->and(Setting::query()->count())->toBe(1);
});

test('is healthy while the last beat is recent and unhealthy once it is not, for someone who kept watching', function (string $now, SchedulerStatus $expected) {
    $this->travelTo('2026-11-27 02:00:00');
    (new SchedulerHeartbeat)->observe();
    $this->travelTo('2026-11-27 03:00:00');
    (new SchedulerHeartbeat)->beat();
    watchSchedulerFrom('2026-11-27 02:01:00', $now);

    expect((new SchedulerHeartbeat)->status())->toBe($expected);
})->with([
    'a minute after the beat' => ['2026-11-27 03:01:00', SchedulerStatus::Healthy],
    'right at the limit' => ['2026-11-27 03:03:00', SchedulerStatus::Healthy],
    'just past the limit' => ['2026-11-27 03:04:00', SchedulerStatus::Unhealthy],
    'an hour after the beat' => ['2026-11-27 04:00:00', SchedulerStatus::Unhealthy],
]);

test('gives a scheduler that was off for a day time to report in instead of calling it unhealthy at once', function () {
    $heartbeat = new SchedulerHeartbeat;
    $this->travelTo('2026-11-26 12:00:00');
    $heartbeat->beat();
    watchSchedulerFrom('2026-11-26 12:00:00', '2026-11-26 12:10:00');

    $this->travelTo('2026-11-27 12:30:00');
    $heartbeat->observe();

    expect($heartbeat->status())->toBe(SchedulerStatus::Waiting);

    watchSchedulerFrom('2026-11-27 12:31:00', '2026-11-27 12:33:00');
    expect($heartbeat->status())->toBe(SchedulerStatus::Waiting);

    $this->travelTo('2026-11-27 12:31:30');
    $heartbeat->beat();
    expect($heartbeat->status())->toBe(SchedulerStatus::Healthy);
});

test('is unhealthy when the scheduler does not report in during the time it was given', function () {
    $heartbeat = new SchedulerHeartbeat;
    $this->travelTo('2026-11-26 12:00:00');
    $heartbeat->beat();

    watchSchedulerFrom('2026-11-27 12:30:00', '2026-11-27 12:34:00');

    expect($heartbeat->status())->toBe(SchedulerStatus::Unhealthy);
});

test('is unhealthy when the scheduler never reports in after anyone started looking', function () {
    watchSchedulerFrom('2026-11-27 12:00:00', '2026-11-27 12:03:00');
    expect((new SchedulerHeartbeat)->status())->toBe(SchedulerStatus::Waiting);

    watchSchedulerFrom('2026-11-27 12:04:00', '2026-11-27 12:04:00');
    expect((new SchedulerHeartbeat)->status())->toBe(SchedulerStatus::Unhealthy);
});

test('treats stored values that are not times as nothing recorded', function (string $key, mixed $stored) {
    Setting::factory()->create(['key' => $key, 'value' => $stored]);

    $heartbeat = new SchedulerHeartbeat;

    expect($heartbeat->lastBeatAt())->toBeNull()
        ->and($heartbeat->status())->toBe(SchedulerStatus::Waiting);
})->with([
    'a beat that is text' => ['scheduler_last_beat_at', 'yesterday-ish'],
    'a beat that is a number' => ['scheduler_last_beat_at', 5],
    'a stretch of watching that is text' => ['scheduler_watch', 'always'],
    'a stretch of watching with no times' => ['scheduler_watch', ['since' => 'never', 'seen' => null]],
]);
