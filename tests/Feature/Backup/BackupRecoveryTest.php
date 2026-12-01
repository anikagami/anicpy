<?php

use App\Backup\BackupLock;
use App\Backup\BackupRecovery;
use App\Backup\RecoveryReport;
use App\Enums\BackupRunStatus;
use App\Models\BackupRun;
use App\Models\Connection;
use App\Models\Snapshot;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Archives;

test('fails the runs a dead backup left running and leaves finished runs and other connections alone', function () {
    $this->travelTo('2026-11-27 03:00:00');
    $connection = Connection::factory()->create();
    $interrupted = BackupRun::factory()->for($connection)->create();
    $finished = BackupRun::factory()->for($connection)->completed()->create();
    $other = BackupRun::factory()->create();

    $report = app(BackupRecovery::class)->recover($connection);

    expect($report->interruptedRuns)->toBe(1)
        ->and($interrupted->refresh()->status)->toBe(BackupRunStatus::Failed)
        ->and($interrupted->error)->toBe('The backup was interrupted before it finished, so nothing from it was stored.')
        ->and($interrupted->finished_at->toDateTimeString())->toBe('2026-11-27 03:00:00')
        ->and($finished->refresh()->status)->toBe(BackupRunStatus::Completed)
        ->and($other->refresh()->status)->toBe(BackupRunStatus::Running);
});

test('removes the temporary files of writes that never completed', function () {
    Storage::fake('backups');
    $connection = Connection::factory()->create();
    $other = Connection::factory()->create();
    $abandoned = Archives::fileFor($connection)->temporaryPath;
    $abandonedToo = Archives::fileFor($connection)->temporaryPath;
    $unrelated = dirname($abandoned).'/notes.txt';
    $othersAbandoned = Archives::fileFor($other)->temporaryPath;
    foreach ([$abandoned, $abandonedToo, $unrelated, $othersAbandoned] as $path) {
        Storage::disk('backups')->put($path, 'partial');
    }

    $report = app(BackupRecovery::class)->recover($connection);

    expect($report->temporaryFiles)->toBe(2)
        ->and(Storage::disk('backups')->allFiles())->toEqualCanonicalizing([$unrelated, $othersAbandoned]);
});

test('removes an archive file that no snapshot indexes and keeps the ones that are indexed', function () {
    Storage::fake('backups');
    $connection = Connection::factory()->create();
    $indexed = Archives::fileFor($connection, createdAt: '2026-11-26 03:00:00')->path;
    $unindexed = Archives::fileFor($connection, createdAt: '2026-11-27 03:00:00')->path;
    Storage::disk('backups')->put($indexed, 'archived');
    Storage::disk('backups')->put($unindexed, 'never committed');
    Snapshot::factory()->for($connection)->create(['version_number' => 1, 'path' => $indexed]);

    $report = app(BackupRecovery::class)->recover($connection);

    expect($report->unindexedFiles)->toBe(1)
        ->and(Storage::disk('backups')->allFiles())->toBe([$indexed])
        ->and(Storage::disk('backups')->get($indexed))->toBe('archived');
});

test('never removes a file that is not a temporary file or a correctly named archive', function () {
    Storage::fake('backups');
    $connection = Connection::factory()->create();
    $directory = "anica/{$connection->uuid}";
    $strangers = ["{$directory}/README.txt", "{$directory}/2026/11/export.json", "{$directory}/2026/20261127T030000Z-v0001.json.gz", "{$directory}/tmp/leftover.txt"];
    foreach ($strangers as $path) {
        Storage::disk('backups')->put($path, 'not ours to remove');
    }

    $report = app(BackupRecovery::class)->recover($connection);

    expect($report->isEmpty())->toBeTrue()
        ->and(Storage::disk('backups')->allFiles())->toEqualCanonicalizing($strangers);
});

test('leaves a connection alone while a backup of it is running', function () {
    Storage::fake('backups');
    $connection = Connection::factory()->create();
    $run = BackupRun::factory()->for($connection)->create();
    $file = Archives::fileFor($connection);
    Storage::disk('backups')->put($file->temporaryPath, 'being written');
    Storage::disk('backups')->put($file->path, 'about to be indexed');
    $lock = app(BackupLock::class)->for($connection);
    $lock->get();

    $report = app(BackupRecovery::class)->recover($connection);

    expect($report)->toBeNull()
        ->and($run->refresh()->status)->toBe(BackupRunStatus::Running)
        ->and(Storage::disk('backups')->allFiles())->toEqualCanonicalizing([$file->temporaryPath, $file->path]);

    $lock->release();
});

test('recovers a connection whose lock was released', function () {
    Storage::fake('backups');
    $connection = Connection::factory()->create();
    $file = Archives::fileFor($connection);
    Storage::disk('backups')->put($file->temporaryPath, 'abandoned');
    $lock = app(BackupLock::class)->for($connection);
    $lock->get();
    $lock->release();

    $report = app(BackupRecovery::class)->recover($connection);

    expect($report->temporaryFiles)->toBe(1)
        ->and(app(BackupLock::class)->for($connection)->get())->toBeTrue();
});

test('reports nothing for a connection with nothing to clean up', function () {
    Storage::fake('backups');

    $report = app(BackupRecovery::class)->recover(Connection::factory()->create());

    expect($report)->toEqual(new RecoveryReport)
        ->and($report->isEmpty())->toBeTrue();
});
