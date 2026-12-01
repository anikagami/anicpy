<?php

use App\Enums\BackupRunStatus;
use App\Enums\BackupTrigger;
use App\Models\BackupRun;
use App\Models\Snapshot;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CanonicalEntries;
use Tests\Support\ScriptedProvider;

test('the backups disk lives in the lists folder of storage rather than the public path', function () {
    $root = config('filesystems.disks.backups.root');

    expect($root)->toBe(storage_path('lists'))
        ->and(str_starts_with($root, public_path()))->toBeFalse()
        ->and(config('filesystems.disks.backups.serve'))->toBeFalse();
});

test('the backups disk writes owner-only files and directories', function () {
    $root = sys_get_temp_dir().'/anicpy-backups-'.uniqid();
    config(['filesystems.disks.backups.root' => $root]);

    try {
        Storage::disk('backups')->put('anica/uuid/2026/11/backup.json.gz', 'content');

        expect(fileperms($root.'/anica/uuid/2026/11/backup.json.gz') & 0777)->toBe(0600)
            ->and(fileperms($root.'/anica') & 0777)->toBe(0700);
    } finally {
        File::deleteDirectory($root);
    }
});

test('the backups disk throws when a write fails', function () {
    $root = sys_get_temp_dir().'/anicpy-backups-'.uniqid();
    config(['filesystems.disks.backups.root' => $root]);
    File::ensureDirectoryExists($root);
    File::put($root.'/blocked', 'a file where a directory is needed');

    try {
        expect(fn () => Storage::disk('backups')->put('blocked/backup.json.gz', 'content'))
            ->toThrow(RuntimeException::class);
    } finally {
        File::deleteDirectory($root);
    }
});

test('database locks are exclusive across lock instances', function () {
    $first = Cache::store('database')->lock('backup:connection-1', 10);
    $second = Cache::store('database')->lock('backup:connection-1', 10);
    $other = Cache::store('database')->lock('backup:connection-2', 10);

    expect($first->get())->toBeTrue()
        ->and($second->get())->toBeFalse()
        ->and($other->get())->toBeTrue();

    $first->release();

    expect($second->get())->toBeTrue();

    $second->release();
    $other->release();
});

test('a due backup is queued by the scheduler and completed by a queue worker with no web request', function () {
    Storage::fake('backups');
    $this->travelTo('2026-11-27 03:00:30');
    config(['queue.default' => 'database']);
    $provider = ScriptedProvider::register();
    $provider->list = CanonicalEntries::populatedList();
    $connection = $provider->connection(attributes: ['next_backup_at' => '2026-11-27 03:00:00']);

    $this->artisan('schedule:run')->assertSuccessful();

    expect(BackupRun::count())->toBe(0);
    $this->assertDatabaseCount('jobs', 1);

    $this->artisan('queue:work', ['--stop-when-empty' => true, '--memory' => 1024, '--quiet' => true])->assertSuccessful();

    $run = BackupRun::sole();
    expect($run->connection_id)->toBe($connection->id)
        ->and($run->trigger)->toBe(BackupTrigger::Scheduled)
        ->and($run->status)->toBe(BackupRunStatus::Completed)
        ->and($run->snapshot_id)->toBe(Snapshot::sole()->id)
        ->and($connection->refresh()->next_backup_at->toDateTimeString())->toBe('2026-12-04 03:00:00');
    $this->assertDatabaseCount('jobs', 0);
    $this->assertDatabaseCount('failed_jobs', 0);
});
