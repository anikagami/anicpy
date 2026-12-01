<?php

use App\Backup\ListCanonicalizer;
use App\Backup\ListVersionReader;
use App\Integrations\Anica\AnicaEntryFormat;
use App\Integrations\Data\MediaList;
use App\Models\Connection;
use App\Models\ListEntry;
use App\Models\ListVersion;
use Tests\Support\CanonicalEntries;
use Tests\Support\StoredVersions;

test('reads a stored version back as the list it was written from', function () {
    $list = CanonicalEntries::populatedList();
    $version = StoredVersions::store(Connection::factory()->create(), $list);

    $read = app(ListVersionReader::class)->read($version);
    $original = app(ListCanonicalizer::class)->canonicalize(new AnicaEntryFormat, $list);

    expect($read->entries)->toEqual($original->entries)
        ->and($read->contentHash)->toBe($original->contentHash)
        ->and($read->hashFormatVersion)->toBe(ListCanonicalizer::FORMAT_VERSION);
});

test('reads an empty version as an empty list', function () {
    $version = StoredVersions::store(Connection::factory()->create(), new MediaList);

    $read = app(ListVersionReader::class)->read($version);

    expect($read)->toHaveCount(0)
        ->and($read->contentHash)->toBe(app(ListCanonicalizer::class)->canonicalize(new AnicaEntryFormat, new MediaList)->contentHash);
});

test('reads only the entries of the version it is given', function () {
    $connection = Connection::factory()->create();
    $older = StoredVersions::store($connection, new MediaList([CanonicalEntries::animeEntry(['providerMediaId' => '1'])]), 1);
    $newer = StoredVersions::store($connection, new MediaList([CanonicalEntries::animeEntry(['providerMediaId' => '2'])]), 2);

    $reader = app(ListVersionReader::class);

    expect(array_map(fn ($entry) => $entry->providerMediaId, $reader->read($older)->entries))->toBe(['1'])
        ->and(array_map(fn ($entry) => $entry->providerMediaId, $reader->read($newer)->entries))->toBe(['2']);
});

test('hashes a version stored under an older format again instead of trusting its stored hashes', function () {
    $list = CanonicalEntries::populatedList();
    $version = StoredVersions::store(Connection::factory()->create(), $list);
    $version->update(['hash_format_version' => 0, 'content_hash' => str_repeat('0', 64)]);
    ListEntry::query()->where('list_version_id', $version->id)->update(['entry_hash' => str_repeat('0', 64)]);

    $reader = app(ListVersionReader::class);
    $read = $reader->read($version->refresh());

    expect($reader->isCurrentFormat($version))->toBeFalse()
        ->and($read->hashFormatVersion)->toBe(ListCanonicalizer::FORMAT_VERSION)
        ->and($read->contentHash)->toBe(app(ListCanonicalizer::class)->canonicalize(new AnicaEntryFormat, $list)->contentHash);
});

test('recognizes a version stored under the current format', function () {
    $version = ListVersion::factory()->create(['hash_format_version' => ListCanonicalizer::FORMAT_VERSION]);

    expect(app(ListVersionReader::class)->isCurrentFormat($version))->toBeTrue();
});
