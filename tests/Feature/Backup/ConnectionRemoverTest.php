<?php

use App\Backup\ArchiveBuilder;
use App\Backup\BackupInProgressException;
use App\Backup\BackupLock;
use App\Backup\ConnectionRemover;
use App\Integrations\Data\MediaList;
use App\Models\BackupRun;
use App\Models\Connection;
use App\Models\Credential;
use App\Models\ListEntry;
use App\Models\ListVersion;
use App\Models\Snapshot;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Archives;
use Tests\Support\CanonicalEntries;

beforeEach(function () {
    Storage::fake('backups');
});

/**
 * Get a list of the given number of entries, so that each version of a connection differs from the one before.
 */
function backupListOf(int $entries): MediaList
{
    return CanonicalEntries::animeListOf(array_map(fn (int $id): array => ['providerMediaId' => (string) $id, 'title' => "Show {$id}"], range(1, $entries)));
}

/**
 * Store two versions for the connection, and leave an unfinished write beside them.
 *
 * @return list<string> The paths of the files written.
 */
function storeBackupsOf(Connection $connection): array
{
    $first = Archives::store($connection, backupListOf(1), '2026-11-01 03:00:00');
    $second = Archives::store($connection, backupListOf(2), '2026-11-02 03:00:00');
    $unfinished = Archives::fileFor($connection, backupListOf(3))->temporaryPath;
    Storage::disk('backups')->put($unfinished, 'partial');

    return [$first->path, $second->path, $unfinished];
}

test('deletes the account with everything stored for it and leaves other accounts alone', function () {
    $connection = Connection::factory()->create();
    $other = Connection::factory()->create();
    Credential::factory()->for($connection)->create();
    BackupRun::factory()->for($connection)->completed()->create();
    $files = storeBackupsOf($connection);
    $othersFiles = storeBackupsOf($other);

    $deleted = app(ConnectionRemover::class)->remove($connection);

    expect($deleted)->toBeTrue()
        ->and(Connection::query()->pluck('id')->all())->toBe([$other->id])
        ->and(Credential::query()->count())->toBe(0)
        ->and(BackupRun::query()->where('connection_id', $connection->id)->count())->toBe(0)
        ->and(Snapshot::query()->where('connection_id', $connection->id)->count())->toBe(0)
        ->and(ListVersion::query()->where('connection_id', $connection->id)->count())->toBe(0)
        ->and(Snapshot::query()->where('connection_id', $other->id)->count())->toBe(2)
        ->and(ListVersion::query()->where('connection_id', $other->id)->count())->toBe(2);
    foreach ($files as $path) {
        expect(Storage::disk('backups')->exists($path))->toBeFalse();
    }
    foreach (array_slice($othersFiles, 0, 2) as $path) {
        expect(Storage::disk('backups')->exists($path))->toBeTrue();
    }
    expect(ListEntry::query()->count())->toBe(ListEntry::query()->whereIn('list_version_id', ListVersion::query()->select('id'))->count());
});

test('deletes an account that never stored anything', function () {
    $connection = Connection::factory()->disconnected()->create();

    expect(app(ConnectionRemover::class)->remove($connection))->toBeTrue()
        ->and(Connection::query()->count())->toBe(0);
});

test('refuses while a backup of the account is running and deletes nothing', function () {
    $connection = Connection::factory()->create();
    $files = storeBackupsOf($connection);
    $lock = app(BackupLock::class)->for($connection);
    $lock->get();

    expect(fn () => app(ConnectionRemover::class)->remove($connection))->toThrow(BackupInProgressException::class);

    expect(Connection::query()->whereKey($connection->id)->exists())->toBeTrue()
        ->and(Snapshot::query()->where('connection_id', $connection->id)->count())->toBe(2)
        ->and(Storage::disk('backups')->exists($files[0]))->toBeTrue();

    $lock->release();
});

test('reports files that cannot be deleted while the account itself is gone', function () {
    Exceptions::fake();
    $connection = Connection::factory()->create();
    storeBackupsOf($connection);
    $disk = Storage::disk('backups');
    $failing = Mockery::mock($disk)->makePartial();
    $failing->shouldReceive('deleteDirectory')->once()->with(app(ArchiveBuilder::class)->directory($connection))->andThrow(new RuntimeException('The disk is read-only.'));
    Storage::set('backups', $failing);

    $deleted = app(ConnectionRemover::class)->remove($connection);

    expect($deleted)->toBeFalse()
        ->and(Connection::query()->count())->toBe(0)
        ->and(Snapshot::query()->count())->toBe(0);
    Exceptions::assertReported(RuntimeException::class);
});
