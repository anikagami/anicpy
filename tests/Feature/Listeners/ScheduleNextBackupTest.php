<?php

use App\Enums\BackupSchedule;
use App\Enums\ConnectionStatus;
use App\Events\ConnectionPaired;
use App\Jobs\RunBackup;
use App\Models\Connection;
use Illuminate\Support\Facades\Queue;

test('puts a new account on the default weekly schedule', function () {
    $this->travelTo('2026-11-27 04:00:00');
    Queue::fake([RunBackup::class]);
    $connection = Connection::factory()->create();

    ConnectionPaired::dispatch($connection, false);

    expect($connection->refresh()->schedule)->toBe(BackupSchedule::Weekly)
        ->and($connection->next_backup_at->toDateTimeString())->toBe('2026-12-04 03:00:00');
});

test('resumes the schedule of a reconnected account from now, however long ago it last backed up', function () {
    $this->travelTo('2026-11-27 04:00:00');
    Queue::fake([RunBackup::class]);
    $connection = Connection::factory()->create([
        'schedule' => BackupSchedule::EveryTwoWeeks,
        'schedule_time' => '08:30',
        'last_synced_at' => '2026-10-01 00:00:00',
        'status' => ConnectionStatus::Connected,
        'next_backup_at' => null,
    ]);

    ConnectionPaired::dispatch($connection, true);

    expect($connection->refresh()->next_backup_at->toDateTimeString())->toBe('2026-12-11 08:30:00');
});

test('leaves a manual account without a due time', function () {
    Queue::fake([RunBackup::class]);
    $connection = Connection::factory()->create(['schedule' => BackupSchedule::Manual]);

    ConnectionPaired::dispatch($connection, true);

    expect($connection->refresh()->next_backup_at)->toBeNull();
});
