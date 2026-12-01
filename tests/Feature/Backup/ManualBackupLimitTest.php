<?php

use App\Backup\BackupSettings;
use App\Backup\ManualBackupLimit;
use App\Enums\BackupRunStatus;
use App\Enums\BackupSchedule;
use App\Enums\BackupTrigger;
use App\Models\BackupRun;
use App\Models\Connection;

test('allows a backup by hand when the account has never been backed up', function () {
    $connection = Connection::factory()->create(['last_synced_at' => null]);

    expect(app(ManualBackupLimit::class)->availableAt($connection))->toBeNull()
        ->and(app(ManualBackupLimit::class)->refusal($connection, 'Anica · akira'))->toBeNull();
});

test('allows the next backup by hand exactly 24 hours after the last successful one, and not a second before', function (string $lastSynced, ?string $availableAt) {
    $this->travelTo('2026-11-27 12:00:00');
    $connection = Connection::factory()->create(['last_synced_at' => $lastSynced]);

    expect(app(ManualBackupLimit::class)->availableAt($connection)?->toDateTimeString())->toBe($availableAt);
})->with([
    'a minute ago' => ['2026-11-27 11:59:00', '2026-11-28 11:59:00'],
    'a second short of 24 hours' => ['2026-11-26 12:00:01', '2026-11-27 12:00:01'],
    'exactly 24 hours ago' => ['2026-11-26 12:00:00', null],
    'a week ago' => ['2026-11-20 12:00:00', null],
]);

test('counts from the last successful backup, whatever kind of schedule the account is on', function (BackupSchedule $schedule) {
    $this->travelTo('2026-11-27 12:00:00');
    $connection = Connection::factory()->create(['schedule' => $schedule, 'last_synced_at' => '2026-11-27 06:00:00']);

    expect(app(ManualBackupLimit::class)->availableAt($connection)?->toDateTimeString())->toBe('2026-11-28 06:00:00');
})->with([
    'manual only' => [BackupSchedule::Manual],
    'weekly' => [BackupSchedule::Weekly],
]);

test('says when the next backup by hand is available, in the administrator\'s timezone', function () {
    $this->travelTo('2026-11-27 12:00:00');
    app(BackupSettings::class)->save('Asia/Jakarta', BackupSchedule::Weekly, null, null);
    $connection = Connection::factory()->create(['last_synced_at' => '2026-11-27 06:00:00']);

    expect(app(ManualBackupLimit::class)->refusal($connection, 'Anica · akira'))
        ->toBe('Backups of Anica · akira by hand are limited to one every 24 hours. The next one is available at Nov 28, 2026 13:00 WIB.');
});

test('pauses requests by hand for 5 minutes after a failed backup, whatever started it', function (BackupTrigger $trigger, string $failedAt, ?string $availableAt) {
    $this->travelTo('2026-11-27 12:00:00');
    $connection = Connection::factory()->create(['last_synced_at' => null]);
    BackupRun::factory()->for($connection)->failed()->create(['trigger' => $trigger, 'started_at' => $failedAt, 'finished_at' => $failedAt]);

    expect(app(ManualBackupLimit::class)->availableAt($connection)?->toDateTimeString())->toBe($availableAt);
})->with([
    'a manual backup that failed 2 minutes ago' => [BackupTrigger::Manual, '2026-11-27 11:58:00', '2026-11-27 12:03:00'],
    'a scheduled backup that failed a moment ago' => [BackupTrigger::Scheduled, '2026-11-27 12:00:00', '2026-11-27 12:05:00'],
    'a failure exactly 5 minutes ago' => [BackupTrigger::Manual, '2026-11-27 11:55:00', null],
    'a failure an hour ago' => [BackupTrigger::Manual, '2026-11-27 11:00:00', null],
]);

test('counts the pause from when the failed backup ended, not from when it started', function () {
    $this->travelTo('2026-11-27 12:00:00');
    $connection = Connection::factory()->create(['last_synced_at' => null]);
    BackupRun::factory()->for($connection)->failed()->create(['started_at' => '2026-11-27 11:50:00', 'finished_at' => '2026-11-27 11:58:00']);

    expect(app(ManualBackupLimit::class)->availableAt($connection)->toDateTimeString())->toBe('2026-11-27 12:03:00');
});

test('only a failed backup pauses requests by hand for 5 minutes', function (BackupRunStatus $status) {
    $this->travelTo('2026-11-27 12:00:00');
    $connection = Connection::factory()->create(['last_synced_at' => null]);
    BackupRun::factory()->for($connection)->create(['status' => $status, 'started_at' => '2026-11-27 11:59:00', 'finished_at' => '2026-11-27 11:59:30']);

    expect(app(ManualBackupLimit::class)->availableAt($connection))->toBeNull();
})->with([
    'running' => [BackupRunStatus::Running],
    'completed' => [BackupRunStatus::Completed],
]);

test('only the failed backups of the account itself pause it', function () {
    $this->travelTo('2026-11-27 12:00:00');
    $connection = Connection::factory()->create(['last_synced_at' => null]);
    BackupRun::factory()->failed()->create(['started_at' => '2026-11-27 11:59:00', 'finished_at' => '2026-11-27 11:59:00']);

    expect(app(ManualBackupLimit::class)->availableAt($connection))->toBeNull();
});

test('waits for the later of the two when a failure follows a success', function () {
    $this->travelTo('2026-11-27 12:00:00');
    $connection = Connection::factory()->create(['last_synced_at' => '2026-11-27 11:00:00']);
    BackupRun::factory()->for($connection)->failed()->create(['started_at' => '2026-11-27 11:59:00', 'finished_at' => '2026-11-27 11:59:00']);

    expect(app(ManualBackupLimit::class)->availableAt($connection)->toDateTimeString())->toBe('2026-11-28 11:00:00')
        ->and(app(ManualBackupLimit::class)->refusal($connection, 'Anica · akira'))->toContain('limited to one every 24 hours');
});

test('says that the last backup failed and when the next one is available', function () {
    $this->travelTo('2026-11-27 12:00:00');
    app(BackupSettings::class)->save('Asia/Jakarta', BackupSchedule::Weekly, null, null);
    $connection = Connection::factory()->create(['last_synced_at' => null]);
    BackupRun::factory()->for($connection)->failed()->create(['started_at' => '2026-11-27 11:58:00', 'finished_at' => '2026-11-27 11:58:00']);

    expect(app(ManualBackupLimit::class)->refusal($connection, 'Anica · akira'))
        ->toBe('The last backup of Anica · akira failed. Backups by hand are paused for 5 minutes after a failure, so the next one is available at Nov 27, 2026 19:03 WIB.');
});
