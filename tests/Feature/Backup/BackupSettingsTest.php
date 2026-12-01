<?php

use App\Backup\BackupSettings;
use App\Enums\BackupSchedule;
use App\Models\Setting;

test('keeps the latest 3 snapshots, backs up weekly and uses the application timezone until told otherwise', function () {
    $settings = app(BackupSettings::class);

    expect($settings->timezone())->toBe(config('app.timezone'))
        ->and($settings->defaultSchedule())->toBe(BackupSchedule::Weekly)
        ->and($settings->defaultKeepLast())->toBe(3)
        ->and($settings->defaultMaxAgeDays())->toBeNull();
});

test('stores the settings and reads them back', function () {
    $settings = app(BackupSettings::class);

    $settings->save('Asia/Jakarta', BackupSchedule::Weekly, 12, 365);

    expect($settings->timezone())->toBe('Asia/Jakarta')
        ->and($settings->defaultSchedule())->toBe(BackupSchedule::Weekly)
        ->and($settings->defaultKeepLast())->toBe(12)
        ->and($settings->defaultMaxAgeDays())->toBe(365);
    expect((new BackupSettings)->defaultKeepLast())->toBe(12);
});

test('saving again replaces the values instead of adding rows, and can go back to keeping everything', function () {
    $settings = app(BackupSettings::class);

    $settings->save('UTC', BackupSchedule::Weekly, 5, 30);
    $settings->save('UTC', BackupSchedule::Weekly, null, null);

    expect(Setting::query()->count())->toBe(4)
        ->and($settings->defaultKeepLast())->toBeNull()
        ->and($settings->defaultMaxAgeDays())->toBeNull();
});

test('a stored value that is no longer valid reads as the default', function (string $key, mixed $value, string $method, mixed $expected) {
    Setting::factory()->create(['key' => $key, 'value' => $value]);

    $actual = app(BackupSettings::class)->{$method}();

    expect($actual)->toBe($expected);
})->with([
    'unknown timezone' => ['timezone', 'Mars/Olympus', 'timezone', 'UTC'],
    'timezone that is not text' => ['timezone', 5, 'timezone', 'UTC'],
    'unknown schedule' => ['default_schedule', 'hourly', 'defaultSchedule', BackupSchedule::Weekly],
    'a schedule that is no longer offered' => ['default_schedule', 'daily', 'defaultSchedule', BackupSchedule::Weekly],
    'retention of zero' => ['default_retention_keep_last', 0, 'defaultKeepLast', 3],
    'negative age' => ['default_retention_max_age_days', -4, 'defaultMaxAgeDays', null],
    'retention that is not a number' => ['default_retention_keep_last', 'many', 'defaultKeepLast', 3],
]);

test('does not report to Anica until told to, and remembers the choice', function () {
    $settings = app(BackupSettings::class);

    expect($settings->reportsStatusToAnica())->toBeFalse();

    $settings->saveReportsStatusToAnica(true);

    expect($settings->reportsStatusToAnica())->toBeTrue()
        ->and((new BackupSettings)->reportsStatusToAnica())->toBeTrue();

    $settings->saveReportsStatusToAnica(false);

    expect((new BackupSettings)->reportsStatusToAnica())->toBeFalse()
        ->and(Setting::query()->where('key', 'report_status_to_anica')->count())->toBe(1);
});

test('a stored value for reporting that is not a yes reads as off', function (mixed $stored) {
    Setting::factory()->create(['key' => 'report_status_to_anica', 'value' => $stored]);

    expect(app(BackupSettings::class)->reportsStatusToAnica())->toBeFalse();
})->with([
    'the text true' => ['true'],
    'a number' => [1],
    'nothing' => [null],
]);
