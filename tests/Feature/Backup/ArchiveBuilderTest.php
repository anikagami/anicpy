<?php

use App\Backup\ArchiveBuilder;
use App\Backup\ArchiveException;
use App\Backup\BackupPlanner;
use App\Backup\SnapshotSerializer;
use App\Integrations\Data\MediaList;
use App\Models\Connection;
use Carbon\CarbonImmutable;
use Tests\Support\Archives;
use Tests\Support\CanonicalEntries;
use Tests\Support\StoredVersions;

test('compresses the JSON document with gzip', function () {
    $connection = Connection::factory()->create();
    $plan = app(BackupPlanner::class)->plan($connection, CanonicalEntries::populatedList());
    $createdAt = CarbonImmutable::parse('2026-11-27 03:00:00', 'UTC');

    $file = app(ArchiveBuilder::class)->build($connection, $plan, $createdAt);

    expect(gzdecode($file->contents))->toBe(app(SnapshotSerializer::class)->serialize($connection, $plan, $createdAt))
        ->and(json_decode(gzdecode($file->contents), true, flags: JSON_THROW_ON_ERROR)['backup_version'])->toBe(1);
});

test('files the archive by provider, connection, UTC year and month with a versioned UTC name', function () {
    $connection = Connection::factory()->create(['provider' => 'anica']);
    $version = StoredVersions::store($connection, CanonicalEntries::populatedList(), 2);
    $connection->ensureList()->update(['current_version_id' => $version->id]);
    $plan = app(BackupPlanner::class)->plan($connection, new MediaList);

    $file = app(ArchiveBuilder::class)->build($connection, $plan, CarbonImmutable::parse('2026-11-27 03:00:00', 'UTC'));

    expect($file->path)->toBe("anica/{$connection->uuid}/2026/11/20261127T030000Z-v0003.json.gz");
});

test('takes the year, month and name from the UTC time, not the time in another zone', function () {
    $connection = Connection::factory()->create(['provider' => 'anica']);
    $plan = app(BackupPlanner::class)->plan($connection, new MediaList);

    $file = app(ArchiveBuilder::class)->build($connection, $plan, CarbonImmutable::parse('2026-12-01 00:30:00', 'Asia/Jakarta'));

    expect($file->path)->toBe("anica/{$connection->uuid}/2026/11/20261130T173000Z-v0001.json.gz");
});

test('keeps different connections in different directories', function () {
    $first = Connection::factory()->create(['provider' => 'anica']);
    $second = Connection::factory()->create(['provider' => 'anica']);
    $createdAt = CarbonImmutable::parse('2026-11-27 03:00:00', 'UTC');

    $firstFile = app(ArchiveBuilder::class)->build($first, app(BackupPlanner::class)->plan($first, new MediaList), $createdAt);
    $secondFile = app(ArchiveBuilder::class)->build($second, app(BackupPlanner::class)->plan($second, new MediaList), $createdAt);

    expect($firstFile->path)->not->toBe($secondFile->path)
        ->and($firstFile->path)->toStartWith("anica/{$first->uuid}/")
        ->and($secondFile->path)->toStartWith("anica/{$second->uuid}/");
});

test('describes the compressed bytes by their SHA-256 and size', function () {
    $connection = Connection::factory()->create();
    $plan = app(BackupPlanner::class)->plan($connection, CanonicalEntries::populatedList());

    $file = app(ArchiveBuilder::class)->build($connection, $plan, CarbonImmutable::parse('2026-11-27 03:00:00', 'UTC'));

    expect($file->checksum)->toBe(hash('sha256', $file->contents))
        ->and($file->sizeBytes)->toBe(strlen($file->contents))
        ->and($file->sizeBytes)->toBeLessThan(strlen((string) gzdecode($file->contents)));
});

test('produces the same bytes for the same backup', function () {
    $connection = Connection::factory()->create();
    $plan = app(BackupPlanner::class)->plan($connection, CanonicalEntries::populatedList());
    $createdAt = CarbonImmutable::parse('2026-11-27 03:00:00', 'UTC');

    $first = app(ArchiveBuilder::class)->build($connection, $plan, $createdAt);
    $second = app(ArchiveBuilder::class)->build($connection, $plan, $createdAt);

    expect($second->contents)->toBe($first->contents)
        ->and($second->checksum)->toBe($first->checksum);
});

test('refuses a provider identifier that could escape its directory', function (string $provider) {
    $connection = Connection::factory()->create(['provider' => $provider]);
    $plan = Archives::plan($connection, new MediaList);

    expect(fn () => app(ArchiveBuilder::class)->build($connection, $plan, now()))
        ->toThrow(ArchiveException::class, 'cannot be used to name an archive directory');
})->with([
    'a parent directory' => ['../anica'],
    'a nested path' => ['anica/other'],
    'upper case' => ['Anica'],
    'an empty identifier' => [''],
]);

test('refuses to build a file for an unchanged list', function () {
    $connection = Connection::factory()->create();
    $version = StoredVersions::store($connection, CanonicalEntries::populatedList(), 1);
    $connection->ensureList()->update(['current_version_id' => $version->id]);
    $plan = app(BackupPlanner::class)->plan($connection, CanonicalEntries::populatedList());

    expect(fn () => app(ArchiveBuilder::class)->build($connection, $plan, now()))
        ->toThrow(LogicException::class, 'creates no version');
});

test('writes to a unique temporary file in the connection directory, beside the year directories', function () {
    $connection = Connection::factory()->create(['provider' => 'anica']);
    $plan = app(BackupPlanner::class)->plan($connection, new MediaList);
    $createdAt = CarbonImmutable::parse('2026-11-27 03:00:00', 'UTC');

    $first = app(ArchiveBuilder::class)->build($connection, $plan, $createdAt);
    $second = app(ArchiveBuilder::class)->build($connection, $plan, $createdAt);

    expect($first->temporaryPath)->toStartWith("anica/{$connection->uuid}/tmp/")
        ->and($first->temporaryPath)->toEndWith('.part')
        ->and($second->temporaryPath)->not->toBe($first->temporaryPath)
        ->and($first->path)->not->toStartWith("anica/{$connection->uuid}/tmp/");
});
