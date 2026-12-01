<?php

use App\Backup\BackupSettings;
use App\Backup\BackupTimeAllocator;
use App\Enums\BackupSchedule;
use App\Models\Connection;

/**
 * Get a time of day as minutes after midnight.
 */
function minutesOfDay(string $time): int
{
    [$hour, $minute] = array_map(intval(...), explode(':', $time));

    return $hour * 60 + $minute;
}

/**
 * Get how many minutes apart two times of day are, going round midnight.
 */
function minutesApart(int $first, int $second): int
{
    $distance = abs($first - $second);

    return min($distance, 24 * 60 - $distance);
}

/**
 * Draw a random time a number of times.
 *
 * @return list<string>
 */
function randomTimes(string $provider = 'anica', int $draws = 150): array
{
    $allocator = app(BackupTimeAllocator::class);

    return array_map(fn () => $allocator->randomFor($provider), range(1, $draws));
}

test('picks a time of day of any hour and minute when the provider has no other account', function () {
    $times = randomTimes(draws: 400);

    expect($times)->each->toMatch('/^([01]\d|2[0-3]):[0-5]\d$/')
        ->and(count(array_unique($times)))->toBeGreaterThan(100)
        ->and(max(array_map(minutesOfDay(...), $times)) - min(array_map(minutesOfDay(...), $times)))->toBeGreaterThan(12 * 60);
});

test('keeps a random time at least 30 minutes from every other account of the provider, going round midnight', function (array $others) {
    foreach ($others as $time) {
        Connection::factory()->create(['schedule_time' => $time]);
    }

    foreach (randomTimes() as $time) {
        foreach ($others as $other) {
            expect(minutesApart(minutesOfDay($time), minutesOfDay($other)))->toBeGreaterThanOrEqual(30);
        }
    }
})->with([
    'one account' => [['03:00']],
    'an account just after midnight' => [['00:10']],
    'an account just before midnight' => [['23:50']],
    'several accounts' => [['03:00', '09:15', '15:40', '21:05']],
]);

test('compares times on one clock, whatever timezone each account is read in', function () {
    app(BackupSettings::class)->save('UTC', BackupSchedule::Weekly, null, null);
    Connection::factory()->create(['schedule_time' => '10:00', 'schedule_timezone' => 'Asia/Jakarta']);

    foreach (randomTimes() as $time) {
        expect(minutesApart(minutesOfDay($time), minutesOfDay('03:00')))->toBeGreaterThanOrEqual(30);
    }
});

test('reads the new account\'s time in the administrator\'s timezone', function () {
    app(BackupSettings::class)->save('Asia/Jakarta', BackupSchedule::Weekly, null, null);
    Connection::factory()->create(['schedule_time' => '03:00', 'schedule_timezone' => 'UTC']);

    foreach (randomTimes() as $time) {
        expect(minutesApart(minutesOfDay($time), minutesOfDay('10:00')))->toBeGreaterThanOrEqual(30);
    }
});

test('takes the roomiest time when the day is too crowded for a gap of 30 minutes', function () {
    foreach (range(0, 35) as $slot) {
        Connection::factory()->create(['schedule_time' => sprintf('%02d:%02d', intdiv($slot * 40, 60), $slot * 40 % 60)]);
    }

    expect(array_map(fn (string $time) => minutesOfDay($time) % 40, randomTimes(draws: 60)))->each->toBe(20);
});

test('does not count accounts of other providers or accounts that are only backed up by hand', function () {
    foreach (range(0, 35) as $slot) {
        $time = sprintf('%02d:%02d', intdiv($slot * 40, 60), $slot * 40 % 60);

        Connection::factory()->create(['provider' => 'mock', 'schedule_time' => $time]);
        Connection::factory()->create(['schedule' => BackupSchedule::Manual, 'schedule_time' => $time]);
    }

    $remainders = array_map(fn (string $time) => minutesOfDay($time) % 40, randomTimes(draws: 200));

    expect(count(array_unique($remainders)))->toBeGreaterThan(30);
});

test('counts an account that is disconnected, because it keeps its time for when it is reconnected', function () {
    Connection::factory()->disconnected()->create(['schedule_time' => '03:00']);

    foreach (randomTimes() as $time) {
        expect(minutesApart(minutesOfDay($time), minutesOfDay('03:00')))->toBeGreaterThanOrEqual(30);
    }
});

test('finds the account a time chosen by hand is too close to, and no account at 10 minutes or more', function (string $chosen, ?string $expected) {
    $close = Connection::factory()->create(['username' => 'close', 'schedule_time' => '03:00']);
    $far = Connection::factory()->create(['username' => 'far', 'schedule_time' => '15:00']);
    $mine = Connection::factory()->create(['username' => 'mine', 'schedule_time' => '09:00']);

    $conflict = app(BackupTimeAllocator::class)->conflictFor($mine, $chosen, null);

    expect($conflict?->username)->toBe($expected);
})->with([
    'at the same time' => ['03:00', 'close'],
    '9 minutes away' => ['03:09', 'close'],
    '10 minutes away' => ['03:10', null],
    'its own time, which is not compared with' => ['09:00', null],
]);

test('names the nearest account when a time chosen by hand is too close to several', function () {
    Connection::factory()->create(['username' => 'farther', 'schedule_time' => '03:00']);
    Connection::factory()->create(['username' => 'nearer', 'schedule_time' => '03:07']);
    $mine = Connection::factory()->create(['schedule_time' => '12:00']);

    expect(app(BackupTimeAllocator::class)->conflictFor($mine, '03:05', null)->username)->toBe('nearer');
});
