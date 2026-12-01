<?php

use App\Backup\BackupSettings;
use App\Backup\NextBackupCalculator;
use App\Enums\BackupSchedule;
use App\Enums\ConnectionStatus;
use App\Models\Connection;
use Carbon\CarbonImmutable;

/**
 * Get the first due time of a schedule that counts from a moment, as a UTC time string, with the given moment as now.
 *
 * @param  array<string, mixed>  $attributes
 */
function firstDueFrom(string $anchor, string $now, BackupSchedule $schedule = BackupSchedule::Weekly, array $attributes = []): ?string
{
    $connection = Connection::factory()->make(array_merge(['schedule' => $schedule], $attributes));

    return app(NextBackupCalculator::class)
        ->firstDue($connection, CarbonImmutable::parse($anchor, 'UTC'), CarbonImmutable::parse($now, 'UTC'))
        ?->toDateTimeString();
}

test('has no due time for a manual schedule', function () {
    $connection = Connection::factory()->make(['schedule' => BackupSchedule::Manual]);
    $calculator = app(NextBackupCalculator::class);
    $moment = CarbonImmutable::parse('2026-11-27 02:00:00', 'UTC');

    expect($calculator->firstDue($connection, $moment, $moment))->toBeNull()
        ->and($calculator->following($connection, $moment, $moment))->toBeNull();
});

test('is due a full interval after the moment it starts counting, at the configured time of day', function (BackupSchedule $schedule, string $time, string $due) {
    $now = '2026-11-27 04:00:00';

    expect(firstDueFrom($now, $now, $schedule, ['schedule_time' => $time]))->toBe($due);
})->with([
    'weekly, at a time earlier in the day' => [BackupSchedule::Weekly, '03:00', '2026-12-04 03:00:00'],
    'weekly, at a time later in the day' => [BackupSchedule::Weekly, '23:30', '2026-12-04 23:30:00'],
    'every two weeks' => [BackupSchedule::EveryTwoWeeks, '03:00', '2026-12-11 03:00:00'],
    'monthly is 30 days, not a day of the calendar' => [BackupSchedule::Monthly, '03:00', '2026-12-27 03:00:00'],
]);

test('never schedules a new account within a day of the backup it has just had', function () {
    expect(firstDueFrom('2026-11-27 23:59:00', '2026-11-27 23:59:00', BackupSchedule::Weekly, ['schedule_time' => '00:01']))
        ->toBe('2026-12-04 00:01:00');
});

test('reads the configured time in the connection timezone', function () {
    $attributes = ['schedule_timezone' => 'Asia/Jakarta'];

    expect(firstDueFrom('2026-11-27 12:00:00', '2026-11-27 12:00:00', BackupSchedule::Weekly, $attributes))->toBe('2026-12-03 20:00:00');
});

test('keeps the local time of day across the end of daylight saving time', function (string $from, string $due) {
    expect(firstDueFrom($from, $from, BackupSchedule::Weekly, ['schedule_timezone' => 'Europe/Amsterdam']))->toBe($due);
})->with([
    'a week that ends before the clocks change' => ['2026-10-13 12:00:00', '2026-10-20 01:00:00'],
    'a week that ends after the clocks change' => ['2026-10-20 12:00:00', '2026-10-27 02:00:00'],
]);

test('falls back to the application timezone when the connection has none or an unknown one', function (?string $timezone) {
    config(['app.timezone' => 'Asia/Jakarta']);

    expect(firstDueFrom('2026-11-27 12:00:00', '2026-11-27 12:00:00', BackupSchedule::Weekly, ['schedule_timezone' => $timezone]))
        ->toBe('2026-12-03 20:00:00');
})->with([
    'no timezone' => [null],
    'an unknown timezone' => ['Mars/Olympus'],
]);

test('reads a backup time in the administrator\'s timezone for an account without one of its own', function () {
    app(BackupSettings::class)->save('Asia/Jakarta', BackupSchedule::Weekly, null, null);
    $now = '2026-11-27 02:00:00';

    expect(firstDueFrom($now, $now))->toBe('2026-12-03 20:00:00')
        ->and(firstDueFrom($now, $now, attributes: ['schedule_timezone' => 'UTC']))->toBe('2026-12-04 03:00:00');
});

test('counts from the last backup, so changing the time does not push the next backup out by a whole interval', function () {
    expect(firstDueFrom('2026-11-25 03:00:00', '2026-11-27 04:00:00', attributes: ['schedule_time' => '05:00']))
        ->toBe('2026-12-02 05:00:00');
});

test('backs up an overdue account at the next occurrence of its time instead of all at once', function (string $time, string $due) {
    expect(firstDueFrom('2026-10-01 03:00:00', '2026-11-27 04:00:00', attributes: ['schedule_time' => $time]))->toBe($due);
})->with([
    'a time that has passed today' => ['03:00', '2026-11-28 03:00:00'],
    'a time that is still ahead today' => ['20:00', '2026-11-27 20:00:00'],
]);

test('follows an occurrence a full interval later', function (BackupSchedule $schedule, string $due) {
    $connection = Connection::factory()->make(['schedule' => $schedule]);
    $first = CarbonImmutable::parse('2026-11-27 03:00:00', 'UTC');

    $next = app(NextBackupCalculator::class)->following($connection, $first, $first->addMinute());

    expect($next->toDateTimeString())->toBe($due);
})->with([
    'weekly' => [BackupSchedule::Weekly, '2026-12-04 03:00:00'],
    'every two weeks' => [BackupSchedule::EveryTwoWeeks, '2026-12-11 03:00:00'],
    'monthly' => [BackupSchedule::Monthly, '2026-12-27 03:00:00'],
]);

test('skips the occurrences that were missed instead of making them up', function (BackupSchedule $schedule, string $due) {
    $connection = Connection::factory()->make(['schedule' => $schedule]);

    $next = app(NextBackupCalculator::class)->following(
        $connection,
        CarbonImmutable::parse('2026-11-01 03:00:00', 'UTC'),
        CarbonImmutable::parse('2026-11-20 10:00:00', 'UTC'),
    );

    expect($next->toDateTimeString())->toBe($due);
})->with([
    'weekly keeps its weekday' => [BackupSchedule::Weekly, '2026-11-22 03:00:00'],
    'every two weeks keeps its weekday' => [BackupSchedule::EveryTwoWeeks, '2026-11-29 03:00:00'],
    'monthly' => [BackupSchedule::Monthly, '2026-12-01 03:00:00'],
]);

test('schedules a connected account from now and gives a manual or unconnected one no due time', function () {
    $this->travelTo('2026-11-27 04:00:00');
    $calculator = app(NextBackupCalculator::class);
    $connected = Connection::factory()->create();
    $manual = Connection::factory()->create(['schedule' => BackupSchedule::Manual, 'next_backup_at' => '2026-11-01 03:00:00']);
    $disconnected = Connection::factory()->create(['status' => ConnectionStatus::Disconnected, 'next_backup_at' => '2026-11-01 03:00:00']);

    $calculator->reschedule($connected);
    $calculator->reschedule($manual);
    $calculator->reschedule($disconnected);

    expect($connected->refresh()->next_backup_at->toDateTimeString())->toBe('2026-12-04 03:00:00')
        ->and($manual->refresh()->next_backup_at)->toBeNull()
        ->and($disconnected->refresh()->next_backup_at)->toBeNull();
});

test('reschedules from the last successful backup, or from now when the account has just been paired', function () {
    $this->travelTo('2026-11-27 04:00:00');
    $calculator = app(NextBackupCalculator::class);
    $synced = Connection::factory()->create(['last_synced_at' => '2026-11-25 03:00:00']);
    $overridden = Connection::factory()->create(['last_synced_at' => '2026-11-25 03:00:00']);

    $calculator->reschedule($synced);
    $calculator->rescheduleFromNow($overridden);

    expect($synced->refresh()->next_backup_at->toDateTimeString())->toBe('2026-12-02 03:00:00')
        ->and($overridden->refresh()->next_backup_at->toDateTimeString())->toBe('2026-12-04 03:00:00');
});
