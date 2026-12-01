<?php

use App\Backup\BackupInProgressException;
use App\Backup\BackupLock;
use App\Backup\BackupRecovery;
use App\Backup\ListVersionReader;
use App\Backup\SnapshotPruner;
use App\Models\BackupRun;
use App\Models\Connection;
use App\Models\ListEntry;
use App\Models\ListVersion;
use App\Models\Snapshot;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Archives;
use Tests\Support\CanonicalEntries;

beforeEach(function () {
    Storage::fake('backups');
    $this->pruner = app(SnapshotPruner::class);
});

/**
 * Store a number of versions, one a day from the given day at three in the morning, each with one entry more.
 */
function storeSnapshots(Connection $connection, int $count, string $firstDay = '2026-11-01'): void
{
    foreach (range(1, $count) as $number) {
        Archives::store(
            $connection,
            CanonicalEntries::animeListOf(array_map(fn (int $id): array => ['providerMediaId' => (string) $id, 'title' => "Show {$id}"], range(1, $number))),
            Date::parse($firstDay)->addDays($number - 1)->format('Y-m-d').' 03:00:00',
        );
    }
}

/**
 * @return list<int>
 */
function keptVersions(Connection $connection): array
{
    return Snapshot::query()->where('connection_id', $connection->id)->orderBy('version_number')->pluck('version_number')->all();
}

test('deleting a snapshot removes its index row and its file', function () {
    $connection = Connection::factory()->create();
    storeSnapshots($connection, 3);
    $snapshot = Snapshot::query()->where('version_number', 1)->sole();

    $this->pruner->delete($snapshot);

    expect(keptVersions($connection))->toBe([2, 3])
        ->and(Storage::disk('backups')->exists($snapshot->path))->toBeFalse()
        ->and(Storage::disk('backups')->allFiles())->toHaveCount(2);
});

test('deleting a snapshot keeps the run that made it, with its counts', function () {
    $connection = Connection::factory()->create();
    storeSnapshots($connection, 2);
    $snapshot = Snapshot::query()->where('version_number', 2)->sole();
    $run = BackupRun::query()->where('snapshot_id', $snapshot->id)->sole();

    $this->pruner->delete($snapshot);

    expect(BackupRun::query()->count())->toBe(2)
        ->and($run->refresh()->snapshot_id)->toBeNull()
        ->and($run->added_count)->toBe(1);
});

test('deleting the snapshots of the working versions leaves both lists whole and readable in SQLite', function () {
    $connection = Connection::factory()->create();
    storeSnapshots($connection, 3);
    $working = [$connection->refresh()->ensureList()->previous_version_id, $connection->ensureList()->current_version_id];

    Snapshot::query()->where('connection_id', $connection->id)->get()->each($this->pruner->delete(...));

    $connection->refresh();
    $reader = app(ListVersionReader::class);

    expect(Snapshot::query()->count())->toBe(0)
        ->and([$connection->ensureList()->previous_version_id, $connection->ensureList()->current_version_id])->toBe($working)
        ->and(ListVersion::query()->count())->toBe(2)
        ->and(count($reader->read($connection->ensureList()->previousVersion)))->toBe(2)
        ->and(count($reader->read($connection->ensureList()->currentVersion)))->toBe(3)
        ->and(ListEntry::query()->count())->toBe(5);
});

test('deleting waits for no one: it is refused while a backup of the account is running', function () {
    $connection = Connection::factory()->create();
    storeSnapshots($connection, 2);
    $snapshot = Snapshot::query()->where('version_number', 1)->sole();
    $lock = app(BackupLock::class)->for($connection);
    $lock->get();

    expect(fn () => $this->pruner->delete($snapshot))->toThrow(BackupInProgressException::class);

    expect(keptVersions($connection))->toBe([1, 2])
        ->and(Storage::disk('backups')->exists($snapshot->path))->toBeTrue();

    $lock->release();
    $this->pruner->delete($snapshot);

    expect(keptVersions($connection))->toBe([2]);
});

test('a file that cannot be removed is reported and left for recovery, never turning the snapshot back on', function () {
    Exceptions::fake();
    $connection = Connection::factory()->create();
    storeSnapshots($connection, 2);
    $snapshot = Snapshot::query()->where('version_number', 1)->sole();
    $disk = Storage::disk('backups');
    $failing = Mockery::mock($disk)->makePartial();
    $failing->shouldReceive('delete')->once()->andThrow(new RuntimeException('The disk is read-only.'));
    Storage::set('backups', $failing);

    $this->pruner->delete($snapshot);

    Exceptions::assertReported(RuntimeException::class);
    expect(keptVersions($connection))->toBe([2])
        ->and($disk->exists($snapshot->path))->toBeTrue();

    Storage::set('backups', $disk);
    $report = app(BackupRecovery::class)->recover($connection);

    expect($report->unindexedFiles)->toBe(1)
        ->and($disk->exists($snapshot->path))->toBeFalse()
        ->and(keptVersions($connection))->toBe([2]);
});

test('deleting a snapshot whose file is already gone still removes it from the index', function () {
    $connection = Connection::factory()->create();
    storeSnapshots($connection, 2);
    $snapshot = Snapshot::query()->where('version_number', 1)->sole();
    Storage::disk('backups')->delete($snapshot->path);

    $this->pruner->delete($snapshot);

    expect(keptVersions($connection))->toBe([2]);
});

test('keeps only the latest N snapshots', function () {
    $connection = Connection::factory()->create(['retention_keep_last' => 3]);
    storeSnapshots($connection, 5);

    expect($this->pruner->prune($connection))->toBe(2)
        ->and(keptVersions($connection))->toBe([3, 4, 5])
        ->and(Storage::disk('backups')->allFiles())->toHaveCount(3);
});

test('never prunes the snapshots of the current and previous versions', function () {
    $connection = Connection::factory()->create(['retention_keep_last' => 1]);
    storeSnapshots($connection, 5);

    expect($this->pruner->prune($connection))->toBe(3)
        ->and(keptVersions($connection))->toBe([4, 5]);
});

test('prunes the snapshots older than the maximum age', function () {
    $connection = Connection::factory()->create(['retention_max_age_days' => 6]);
    storeSnapshots($connection, 6);
    $this->travelTo('2026-11-10 03:00:00');

    expect($this->pruner->prune($connection))->toBe(3)
        ->and(keptVersions($connection))->toBe([4, 5, 6]);
});

test('the working versions are kept even when they are older than the maximum age', function () {
    $connection = Connection::factory()->create(['retention_max_age_days' => 1]);
    storeSnapshots($connection, 5);
    $this->travelTo('2027-06-01 00:00:00');

    expect($this->pruner->prune($connection))->toBe(3)
        ->and(keptVersions($connection))->toBe([4, 5]);
});

test('with both limits a snapshot goes once it falls outside either', function () {
    $connection = Connection::factory()->create(['retention_keep_last' => 5, 'retention_max_age_days' => 4]);
    storeSnapshots($connection, 6);
    $this->travelTo('2026-11-07 03:00:00');

    expect($this->pruner->expired($connection)->pluck('version_number')->all())->toBe([1, 2]);
});

test('lists what retention would delete oldest first without deleting anything', function () {
    $connection = Connection::factory()->create(['retention_keep_last' => 2]);
    storeSnapshots($connection, 5);

    $expired = $this->pruner->expired($connection);

    expect($expired->pluck('version_number')->all())->toBe([1, 2, 3])
        ->and(keptVersions($connection))->toBe([1, 2, 3, 4, 5]);
});

test('with no retention nothing is ever pruned', function () {
    $connection = Connection::factory()->create();
    storeSnapshots($connection, 4);
    $this->travelTo('2036-01-01 00:00:00');

    expect($this->pruner->expired($connection))->toBeEmpty()
        ->and($this->pruner->prune($connection))->toBe(0)
        ->and(keptVersions($connection))->toBe([1, 2, 3, 4]);
});

test('pruning is refused while a backup is running, but not for a caller that holds the lock', function () {
    $connection = Connection::factory()->create(['retention_keep_last' => 2]);
    storeSnapshots($connection, 4);
    $lock = app(BackupLock::class)->for($connection);
    $lock->get();

    expect(fn () => $this->pruner->prune($connection))->toThrow(BackupInProgressException::class)
        ->and(keptVersions($connection))->toBe([1, 2, 3, 4]);
    expect($this->pruner->pruneWhileLocked($connection))->toBe(2)
        ->and(keptVersions($connection))->toBe([3, 4]);
});

test('pruning one account never touches another\'s snapshots', function () {
    $pruned = Connection::factory()->create(['retention_keep_last' => 2]);
    $other = Connection::factory()->create(['retention_keep_last' => null]);
    storeSnapshots($pruned, 4);
    storeSnapshots($other, 4);

    $this->pruner->prune($pruned);

    expect(keptVersions($pruned))->toBe([3, 4])
        ->and(keptVersions($other))->toBe([1, 2, 3, 4])
        ->and(Storage::disk('backups')->allFiles())->toHaveCount(6);
});
