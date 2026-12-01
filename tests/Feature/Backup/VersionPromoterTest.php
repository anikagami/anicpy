<?php

use App\Backup\ArchiveException;
use App\Backup\ListVersionReader;
use App\Backup\StaleBackupException;
use App\Backup\VersionPromoter;
use App\Enums\BackupRunStatus;
use App\Integrations\Data\MediaList;
use App\Models\Connection;
use App\Models\ListEntry;
use App\Models\ListVersion;
use App\Models\Snapshot;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Archives;
use Tests\Support\CanonicalEntries;
use Tests\Support\StoredVersions;

test('indexes the snapshot with the facts of its file and of the list', function () {
    Storage::fake('backups');
    $connection = Connection::factory()->create();
    $backup = Archives::prepare($connection, CanonicalEntries::populatedList());

    $snapshot = app(VersionPromoter::class)->promote($connection, $backup['run'], $backup['plan'], $backup['file'], CarbonImmutable::parse('2026-11-27 03:00:00', 'UTC'));

    expect($snapshot->connection_id)->toBe($connection->id)
        ->and($snapshot->version_number)->toBe(1)
        ->and($snapshot->path)->toBe($backup['file']->path)
        ->and($snapshot->content_hash)->toBe($backup['plan']->candidate->contentHash)
        ->and($snapshot->hash_format_version)->toBe(3)
        ->and($snapshot->file_checksum)->toBe($backup['file']->checksum)
        ->and($snapshot->size_bytes)->toBe($backup['file']->sizeBytes)
        ->and($snapshot->entry_count)->toBe(2)
        ->and($snapshot->change_summary)->toBe(['added' => 2, 'removed' => 0, 'updated' => 0])
        ->and($snapshot->created_at->toDateTimeString())->toBe('2026-11-27 03:00:00');
});

test('stores the version and its entries so that they read back as the planned list', function () {
    Storage::fake('backups');
    $connection = Connection::factory()->create();
    $backup = Archives::prepare($connection, CanonicalEntries::populatedList());

    app(VersionPromoter::class)->promote($connection, $backup['run'], $backup['plan'], $backup['file'], now());

    $version = $connection->ensureList()->currentVersion()->firstOrFail();
    $read = app(ListVersionReader::class)->read($version);

    expect($version->version_number)->toBe(1)
        ->and($version->content_hash)->toBe($backup['plan']->candidate->contentHash)
        ->and($version->hash_format_version)->toBe(3)
        ->and($version->entry_count)->toBe(2)
        ->and($version->change_summary)->toBe(['added' => 2, 'removed' => 0, 'updated' => 0])
        ->and($read->entries)->toEqual($backup['plan']->candidate->entries)
        ->and($read->contentHash)->toBe($backup['plan']->candidate->contentHash)
        ->and($version->entries()->pluck('entry_hash', 'provider_media_id')->all())->toBe([
            '1' => $backup['plan']->candidate->hashOf($backup['plan']->candidate->entries[0]),
            '2' => $backup['plan']->candidate->hashOf($backup['plan']->candidate->entries[1]),
        ]);
});

test('stores a verified empty list as a version with no entries', function () {
    Storage::fake('backups');
    $connection = Connection::factory()->create();
    $backup = Archives::prepare($connection, new MediaList);

    $snapshot = app(VersionPromoter::class)->promote($connection, $backup['run'], $backup['plan'], $backup['file'], now());

    expect($snapshot->entry_count)->toBe(0)
        ->and($connection->ensureList()->currentVersion()->firstOrFail()->entry_count)->toBe(0)
        ->and(ListEntry::count())->toBe(0);
});

test('makes the new version current and the version that was current the previous one', function () {
    Storage::fake('backups');
    $connection = Connection::factory()->create();
    $first = StoredVersions::store($connection, CanonicalEntries::populatedList(), 1);
    $connection->ensureList()->update(['current_version_id' => $first->id]);
    $backup = Archives::prepare($connection, new MediaList([CanonicalEntries::animeEntry(['providerMediaId' => '1', 'episodesWatched' => 4])]));

    app(VersionPromoter::class)->promote($connection, $backup['run'], $backup['plan'], $backup['file'], now());

    $connection->refresh();

    expect($connection->ensureList()->previous_version_id)->toBe($first->id)
        ->and($connection->ensureList()->currentVersion->version_number)->toBe(2)
        ->and(ListVersion::query()->orderBy('version_number')->pluck('version_number')->all())->toBe([1, 2]);
});

test('prunes the older working version and its entries but keeps its snapshot in the index', function () {
    Storage::fake('backups');
    $connection = Connection::factory()->create();
    $first = StoredVersions::store($connection, CanonicalEntries::populatedList(), 1);
    $second = StoredVersions::store($connection, new MediaList([CanonicalEntries::animeEntry(['providerMediaId' => '1', 'episodesWatched' => 4])]), 2);
    $connection->ensureList()->update(['previous_version_id' => $first->id, 'current_version_id' => $second->id]);
    Snapshot::factory()->for($connection)->create(['version_number' => 1]);
    Snapshot::factory()->for($connection)->create(['version_number' => 2]);
    $backup = Archives::prepare($connection, new MediaList([CanonicalEntries::animeEntry(['providerMediaId' => '1', 'episodesWatched' => 5])]));

    app(VersionPromoter::class)->promote($connection, $backup['run'], $backup['plan'], $backup['file'], now());

    $connection->refresh();

    expect(ListVersion::query()->orderBy('version_number')->pluck('version_number')->all())->toBe([2, 3])
        ->and($connection->ensureList()->previous_version_id)->toBe($second->id)
        ->and($connection->ensureList()->currentVersion->version_number)->toBe(3)
        ->and(ListEntry::query()->distinct()->pluck('list_version_id')->sort()->values()->all())->toBe([$second->id, $connection->ensureList()->current_version_id])
        ->and(Snapshot::query()->orderBy('version_number')->pluck('version_number')->all())->toBe([1, 2, 3]);
});

test('moves the last sync and the last change and completes the run with the change counts', function () {
    Storage::fake('backups');
    $this->travelTo('2026-11-27 03:00:05');
    $connection = Connection::factory()->create();
    $backup = Archives::prepare($connection, CanonicalEntries::populatedList());

    $snapshot = app(VersionPromoter::class)->promote($connection, $backup['run'], $backup['plan'], $backup['file'], CarbonImmutable::parse('2026-11-27 03:00:00', 'UTC'));

    $run = $backup['run']->fresh();

    expect($connection->last_synced_at->toDateTimeString())->toBe('2026-11-27 03:00:05')
        ->and($connection->last_changed_at->toDateTimeString())->toBe('2026-11-27 03:00:00')
        ->and($run->status)->toBe(BackupRunStatus::Completed)
        ->and($run->snapshot_id)->toBe($snapshot->id)
        ->and([$run->added_count, $run->removed_count, $run->updated_count])->toBe([2, 0, 0])
        ->and($run->finished_at->toDateTimeString())->toBe('2026-11-27 03:00:05')
        ->and($run->error)->toBeNull();
});

test('refuses to promote the same plan twice and keeps the one version it made', function () {
    Storage::fake('backups');
    $connection = Connection::factory()->create();
    $backup = Archives::prepare($connection, CanonicalEntries::populatedList());
    app(VersionPromoter::class)->promote($connection, $backup['run'], $backup['plan'], $backup['file'], now());

    expect(fn () => app(VersionPromoter::class)->promote($connection, $backup['run'], $backup['plan'], $backup['file'], now()))
        ->toThrow(StaleBackupException::class, 'The list changed while this backup was running');

    expect(Snapshot::count())->toBe(1)
        ->and(ListVersion::count())->toBe(1)
        ->and(ListEntry::count())->toBe(2);
});

test('refuses a plan that was made before another backup of the connection finished', function () {
    Storage::fake('backups');
    $connection = Connection::factory()->create();
    $slow = Archives::prepare($connection, CanonicalEntries::populatedList(), '2026-11-27 03:00:00');
    $fast = Archives::prepare($connection, new MediaList([CanonicalEntries::animeEntry()]), '2026-11-27 03:00:01');
    app(VersionPromoter::class)->promote($connection, $fast['run'], $fast['plan'], $fast['file'], now());

    expect(fn () => app(VersionPromoter::class)->promote($connection, $slow['run'], $slow['plan'], $slow['file'], now()))
        ->toThrow(StaleBackupException::class);

    expect($connection->ensureList()->currentVersion()->firstOrFail()->entry_count)->toBe(1)
        ->and(Snapshot::count())->toBe(1);
});

test('indexes nothing when the archive file is not on the disk', function () {
    Storage::fake('backups');
    $connection = Connection::factory()->create();
    $backup = Archives::prepare($connection, CanonicalEntries::populatedList());
    Storage::disk('backups')->delete($backup['file']->path);

    expect(fn () => app(VersionPromoter::class)->promote($connection, $backup['run'], $backup['plan'], $backup['file'], now()))
        ->toThrow(ArchiveException::class, 'file is missing');

    expect(Snapshot::count())->toBe(0)
        ->and(ListVersion::count())->toBe(0)
        ->and($connection->fresh()->ensureList()->current_version_id)->toBeNull();
});

test('rolls back every change when a step fails and keeps the last committed versions', function () {
    Storage::fake('backups');
    $connection = Connection::factory()->create();
    $first = StoredVersions::store($connection, CanonicalEntries::populatedList(), 1);
    $connection->ensureList()->update(['current_version_id' => $first->id, 'last_synced_at' => null]);
    $backup = Archives::prepare($connection, new MediaList([CanonicalEntries::animeEntry(['providerMediaId' => '1', 'episodesWatched' => 4])]));
    DB::listen(function ($query): void {
        if (str_starts_with($query->sql, 'update "connections"')) {
            throw new RuntimeException('simulated failure');
        }
    });

    expect(fn () => app(VersionPromoter::class)->promote($connection, $backup['run'], $backup['plan'], $backup['file'], now()))
        ->toThrow(RuntimeException::class, 'simulated failure');

    $connection->refresh();

    expect(Snapshot::count())->toBe(0)
        ->and(ListVersion::query()->pluck('version_number')->all())->toBe([1])
        ->and(ListEntry::count())->toBe(2)
        ->and($connection->ensureList()->current_version_id)->toBe($first->id)
        ->and($connection->ensureList()->previous_version_id)->toBeNull()
        ->and($connection->last_synced_at)->toBeNull()
        ->and($backup['run']->fresh()->status)->toBe(BackupRunStatus::Running);
});
