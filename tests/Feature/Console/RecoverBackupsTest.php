<?php

use App\Backup\BackupLock;
use App\Enums\BackupRunStatus;
use App\Models\BackupRun;
use App\Models\Connection;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Archives;

test('recovers every connection whatever its status and reports what it cleaned up', function () {
    Storage::fake('backups');
    $connected = Connection::factory()->create();
    $disconnected = Connection::factory()->disconnected()->create();
    foreach ([$connected, $disconnected] as $connection) {
        BackupRun::factory()->for($connection)->create();
        Storage::disk('backups')->put(Archives::fileFor($connection)->temporaryPath, 'abandoned');
    }
    Storage::disk('backups')->put(Archives::fileFor($connected)->path, 'never committed');

    $this->artisan('backup:recover')
        ->expectsOutputToContain('Failed 2 interrupted runs, removed 2 temporary files and 1 unindexed archive file.')
        ->assertSuccessful();

    expect(BackupRun::where('status', BackupRunStatus::Running)->count())->toBe(0)
        ->and(Storage::disk('backups')->allFiles())->toBe([]);
});

test('skips a connection with a backup running and leaves its files alone', function () {
    Storage::fake('backups');
    $busy = Connection::factory()->create();
    $idle = Connection::factory()->create();
    $busyFile = Archives::fileFor($busy)->temporaryPath;
    Storage::disk('backups')->put($busyFile, 'being written');
    Storage::disk('backups')->put(Archives::fileFor($idle)->temporaryPath, 'abandoned');
    $lock = app(BackupLock::class)->for($busy);
    $lock->get();

    $this->artisan('backup:recover')
        ->expectsOutputToContain('removed 1 temporary file')
        ->expectsOutputToContain('Skipped 1 with a backup running.')
        ->assertSuccessful();

    expect(Storage::disk('backups')->allFiles())->toBe([$busyFile]);

    $lock->release();
});

test('has nothing to report on a clean installation', function () {
    Storage::fake('backups');
    Connection::factory()->create();

    $this->artisan('backup:recover')
        ->expectsOutputToContain('Failed 0 interrupted runs, removed 0 temporary files and 0 unindexed archive files.')
        ->assertSuccessful();
});
