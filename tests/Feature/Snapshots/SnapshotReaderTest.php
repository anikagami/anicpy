<?php

use App\Backup\ArchiveException;
use App\Backup\ListComparator;
use App\Backup\ListVersionReader;
use App\Backup\SnapshotReader;
use App\Enums\MediaType;
use App\Integrations\AniList\AniListEntryMapper;
use App\Integrations\Data\MediaList;
use App\Models\Connection;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AniListFixtures;
use Tests\Support\Archives;
use Tests\Support\CanonicalEntries;

beforeEach(function () {
    Storage::fake('backups');
    $this->snapshot = Archives::store(Connection::factory()->create(['username' => 'akira']), CanonicalEntries::populatedList());
    $this->reader = app(SnapshotReader::class);
});

test('hands out the archive file exactly as it was stored', function () {
    expect($this->reader->compressed($this->snapshot))->toBe(Storage::disk('backups')->get($this->snapshot->path))
        ->and($this->reader->exists($this->snapshot))->toBeTrue();
});

test('hands out the decompressed document that the archive holds', function () {
    $document = json_decode($this->reader->json($this->snapshot), true);

    expect($this->reader->json($this->snapshot))->toBe(gzdecode($this->reader->compressed($this->snapshot)))
        ->and($document['backup_version'])->toBe(1)
        ->and($document['username'])->toBe('akira')
        ->and($document['animelist'])->toHaveCount(2);
});

test('refuses a file that is missing', function () {
    Storage::disk('backups')->delete($this->snapshot->path);

    expect($this->reader->exists($this->snapshot))->toBeFalse();
    expect(fn () => $this->reader->compressed($this->snapshot))->toThrow(ArchiveException::class, 'missing');
    expect(fn () => $this->reader->json($this->snapshot))->toThrow(ArchiveException::class, 'missing');
});

test('refuses a file that no longer matches its recorded checksum', function (string $replacement) {
    Storage::disk('backups')->put($this->snapshot->path, $replacement);

    expect(fn () => $this->reader->compressed($this->snapshot))->toThrow(ArchiveException::class, 'checksum');
    expect(fn () => $this->reader->json($this->snapshot))->toThrow(ArchiveException::class, 'checksum');
})->with([
    'truncated' => ['short'],
    'same size but different bytes' => [fn () => str_repeat('x', 1)],
]);

test('refuses a stored file that is not gzip even when its checksum was recorded for it', function () {
    $bytes = 'not gzip at all';
    Storage::disk('backups')->put($this->snapshot->path, $bytes);
    $this->snapshot->forceFill(['size_bytes' => strlen($bytes), 'file_checksum' => hash('sha256', $bytes)])->save();

    expect(fn () => $this->reader->json($this->snapshot))->toThrow(ArchiveException::class, 'decompressed');
});

test('reads the archive back as the same list the version was stored from', function () {
    $version = $this->snapshot->connection->ensureList()->currentVersion;

    $fromArchive = $this->reader->list($this->snapshot);
    $fromDatabase = app(ListVersionReader::class)->read($version);

    expect($fromArchive->contentHash)->toBe($fromDatabase->contentHash)
        ->and($fromArchive->contentHash)->toBe($this->snapshot->content_hash)
        ->and(count($fromArchive))->toBe(2);
    expect(app(ListComparator::class)->compare($fromDatabase, $fromArchive)->isEmpty())->toBeTrue();
});

test('keeps the account\'s own data and the details of the anime when reading a list back', function () {
    $entry = $this->reader->list($this->snapshot)->entry('1');

    expect($entry->title)->toBe('Cowboy Bebop')
        ->and($entry->fields['score'])->toBe('8.50')
        ->and($entry->fields['started_at'])->toBe('2026-11-01')
        ->and($entry->fields['watched_episode_numbers'])->toBe([1, 2, 3])
        ->and($entry->fields['note'])->toBe(['body' => 'Rewatching', 'updated_at' => '2026-11-27T08:53:35.578000Z'])
        ->and($entry->fields['reminder'])->toBe(['remind_at' => '2026-12-01T09:00:00.000000Z', 'when_finished' => false])
        ->and($entry->fields['title_english'])->toBe('Cowboy Bebop (English)')
        ->and($entry->fields['title_japanese'])->toBe('カウボーイビバップ')
        ->and($entry->fields['type'])->toBe('tv')
        ->and($entry->fields['airing_status'])->toBe('finished')
        ->and($entry->fields['is_nsfw'])->toBeFalse()
        ->and($entry->fields['anilist_id'])->toBe('1')
        ->and($entry->fields['myanimelist_id'])->toBe('1')
        ->and($entry->fields['reported_episode_count'])->toBe(26);
});

test('reads an AniList archive back as the same list, with the title to display and the titles in every language', function (MediaType $type, Closure $item, string $title) {
    $connection = Connection::factory()->create(['provider' => 'anilist', 'username' => 'akira']);
    $snapshot = Archives::store($connection, new MediaList([(new AniListEntryMapper)->map($item(), $type)]), type: $type);

    $document = json_decode($this->reader->json($snapshot), true);
    $fromArchive = $this->reader->list($snapshot);
    $fromDatabase = app(ListVersionReader::class)->read($connection->ensureList($type)->currentVersion);

    expect($document[$type->listKey()][0]['title'])->toBe($title)
        ->and($fromArchive->contentHash)->toBe($fromDatabase->contentHash)
        ->and($fromArchive->entries[0]->title)->toBe($title)
        ->and($fromArchive->entries[0]->fields['titles'])->toBe($fromDatabase->entries[0]->fields['titles'])
        ->and($fromArchive->entries[0]->fields['titles']['english'])->toBe("{$title} English");
    expect(app(ListComparator::class)->compare($fromDatabase, $fromArchive)->isEmpty())->toBeTrue();
})->with([
    'an anime' => [MediaType::Anime, fn () => AniListFixtures::entry(1), 'Anime 1'],
    'a manga' => [MediaType::Manga, fn () => AniListFixtures::mangaEntry(2), 'Manga 2'],
]);

test('refuses an archive that is not a snapshot document this version understands', function (string $document) {
    $bytes = gzencode($document);
    Storage::disk('backups')->put($this->snapshot->path, $bytes);
    $this->snapshot->forceFill(['size_bytes' => strlen($bytes), 'file_checksum' => hash('sha256', $bytes)])->save();

    expect(fn () => $this->reader->list($this->snapshot))->toThrow(ArchiveException::class);
})->with([
    'not json' => ['{not json'],
    'a list instead of a document' => ['[1, 2, 3]'],
    'a newer schema' => ['{"schema_version": 99, "animelist": []}'],
    'no list' => ['{"schema_version": 1}'],
    'an entry without an ID' => ['{"schema_version": 1, "animelist": [{"title": "No ID"}]}'],
    'a date that is not a date' => ['{"schema_version": 1, "animelist": [{"provider_anime_id": "1", "title": "A", "started_at": "yesterday"}]}'],
]);

test('does not read a list from a file that fails its checksum', function () {
    Storage::disk('backups')->put($this->snapshot->path, 'tampered');

    expect(fn () => $this->reader->list($this->snapshot))->toThrow(ArchiveException::class, 'checksum');
});
