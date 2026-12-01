<?php

use App\Models\Connection;
use App\Models\ListVersion;
use App\Models\Snapshot;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

test('a snapshot gets a UUID and a creation time', function () {
    $snapshot = Snapshot::factory()->create()->fresh();

    expect(Str::isUuid($snapshot->uuid))->toBeTrue()
        ->and($snapshot->created_at)->not->toBeNull()
        ->and($snapshot->getRouteKeyName())->toBe('uuid');
});

test('a snapshot records its archive file details', function () {
    $snapshot = Snapshot::factory()->create([
        'path' => 'anica/some-uuid/2026/11/20261127T030000Z-v0003.json.gz',
        'size_bytes' => 12345,
        'entry_count' => 7,
        'change_summary' => ['added' => 1, 'removed' => 2, 'updated' => 3],
    ])->fresh();

    expect($snapshot->path)->toBe('anica/some-uuid/2026/11/20261127T030000Z-v0003.json.gz')
        ->and($snapshot->size_bytes)->toBe(12345)
        ->and($snapshot->entry_count)->toBe(7)
        ->and($snapshot->change_summary)->toBe(['added' => 1, 'removed' => 2, 'updated' => 3]);
});

test('a connection has one snapshot per version number', function () {
    $connection = Connection::factory()->create();
    Snapshot::factory()->for($connection)->create(['version_number' => 1]);
    Snapshot::factory()->for($connection)->create(['version_number' => 2]);
    Snapshot::factory()->create(['version_number' => 1]);

    expect(fn () => Snapshot::factory()->for($connection)->create(['version_number' => 2]))
        ->toThrow(UniqueConstraintViolationException::class)
        ->and($connection->snapshots)->toHaveCount(2);
});

test('an archive file is indexed only once', function () {
    Snapshot::factory()->create(['path' => 'anica/uuid/2026/11/file-v0001.json.gz']);

    expect(fn () => Snapshot::factory()->create(['path' => 'anica/uuid/2026/11/file-v0001.json.gz']))
        ->toThrow(UniqueConstraintViolationException::class);
});

test('snapshots outlive the working versions they were taken from', function () {
    $connection = Connection::factory()->create();
    $version = ListVersion::factory()->for($connection)->create(['version_number' => 1]);
    Snapshot::factory()->for($connection)->create(['version_number' => 1]);

    $version->delete();

    expect(Snapshot::query()->count())->toBe(1);
});

test('a connection with archived snapshots cannot be deleted', function () {
    $snapshot = Snapshot::factory()->create();

    expect(fn () => $snapshot->connection->delete())->toThrow(QueryException::class)
        ->and(Snapshot::query()->count())->toBe(1);
});
