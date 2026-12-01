<?php

use App\Backup\BackupPlanner;
use App\Backup\SnapshotSerializer;
use App\Integrations\Data\MediaList;
use App\Models\Connection;
use App\Models\Credential;
use App\Models\ProviderConfiguration;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Tests\Support\CanonicalEntries;
use Tests\Support\StoredVersions;

test('describes the backup, the provider account and the list in one document', function () {
    $connection = Connection::factory()->create(['provider' => 'anica', 'provider_user_id' => '4242', 'username' => 'tester']);
    $plan = app(BackupPlanner::class)->plan($connection, CanonicalEntries::populatedList());

    $document = app(SnapshotSerializer::class)->document($connection, $plan, CarbonImmutable::parse('2026-11-27 03:00:00', 'UTC'));

    expect(Arr::except($document, 'animelist'))->toBe([
        'schema_version' => 3,
        'provider' => 'anica',
        'media_type' => 'anime',
        'account_id' => '4242',
        'username' => 'tester',
        'backup_version' => 1,
        'created_at' => '2026-11-27T03:00:00Z',
        'content_hash' => $plan->candidate->contentHash,
        'hash_format_version' => 3,
        'entry_count' => 2,
        'change_summary' => ['added' => 2, 'removed' => 0, 'updated' => 0],
    ]);
});

test('exports every entry as one flat record, where only the watched episode numbers, the note and the reminder hold more than one value', function () {
    $connection = Connection::factory()->create();
    $plan = app(BackupPlanner::class)->plan($connection, CanonicalEntries::populatedList());

    $document = app(SnapshotSerializer::class)->document($connection, $plan, CarbonImmutable::parse('2026-11-27 03:00:00', 'UTC'));

    expect($document['animelist'])->toHaveCount(2)
        ->and($document['animelist'][0])->toBe([
            'provider_anime_id' => '1',
            'title' => 'Cowboy Bebop',
            'title_english' => 'Cowboy Bebop (English)',
            'title_japanese' => 'カウボーイビバップ',
            'type' => 'tv',
            'airing_status' => 'finished',
            'is_nsfw' => false,
            'anilist_id' => '1',
            'myanimelist_id' => '1',
            'episodes_total' => 24,
            'reported_episode_count' => 26,
            'status' => 'watching',
            'score' => '8.50',
            'episodes_watched' => 3,
            'started_at' => '2026-11-01',
            'completed_at' => null,
            'watched_episode_numbers' => [1, 2, 3],
            'note' => ['body' => 'Rewatching', 'updated_at' => '2026-11-27T08:53:35.578000Z'],
            'reminder' => ['remind_at' => '2026-12-01T09:00:00.000000Z', 'when_finished' => false],
        ])
        ->and($document['animelist'][1]['watched_episode_numbers'])->toBe([13, 15, 16])
        ->and($document['animelist'][1]['note'])->toBeNull()
        ->and($document['animelist'][1]['reminder'])->toBeNull();
});

test('exports an empty list as a document with no entries', function () {
    $connection = Connection::factory()->create();
    $plan = app(BackupPlanner::class)->plan($connection, new MediaList);

    $document = app(SnapshotSerializer::class)->document($connection, $plan, CarbonImmutable::parse('2026-11-27 03:00:00', 'UTC'));

    expect($document['entry_count'])->toBe(0)
        ->and($document['animelist'])->toBe([])
        ->and($document['change_summary'])->toBe(['added' => 0, 'removed' => 0, 'updated' => 0]);
});

test('numbers the document after the current version and summarizes the changes since it', function () {
    $connection = Connection::factory()->create();
    $version = StoredVersions::store($connection, CanonicalEntries::populatedList(), 4);
    $connection->ensureList()->update(['current_version_id' => $version->id]);
    $plan = app(BackupPlanner::class)->plan($connection, new MediaList([CanonicalEntries::animeEntry(['providerMediaId' => '1', 'episodesWatched' => 4])]));

    $document = app(SnapshotSerializer::class)->document($connection, $plan, CarbonImmutable::parse('2026-11-27 03:00:00', 'UTC'));

    expect($document['backup_version'])->toBe(5)
        ->and($document['change_summary'])->toBe(['added' => 0, 'removed' => 1, 'updated' => 1]);
});

test('states the creation time in UTC whatever zone it is given in', function () {
    $connection = Connection::factory()->create();
    $plan = app(BackupPlanner::class)->plan($connection, new MediaList);

    $document = app(SnapshotSerializer::class)->document($connection, $plan, CarbonImmutable::parse('2026-11-27 10:00:00', 'Asia/Jakarta'));

    expect($document['created_at'])->toBe('2026-11-27T03:00:00Z');
});

test('keeps slashes and Unicode readable in the JSON text', function () {
    $connection = Connection::factory()->create();
    $plan = app(BackupPlanner::class)->plan($connection, new MediaList([
        CanonicalEntries::animeEntry(['title' => '進撃の巨人', 'notes' => 'see https://example.com/a/b']),
    ]));

    $json = app(SnapshotSerializer::class)->serialize($connection, $plan, CarbonImmutable::parse('2026-11-27 03:00:00', 'UTC'));

    expect($json)->toContain('"title": "進撃の巨人"')
        ->and($json)->toContain('see https://example.com/a/b');
});

test('never includes credentials or application secrets', function () {
    config(['app.key' => 'base64:'.base64_encode('0123456789abcdef0123456789abcdef')]);
    $connection = Connection::factory()->create(['provider' => 'anica', 'username' => 'tester']);
    Credential::factory()->for($connection)->create([
        'token' => 'access-token-that-must-not-leak',
        'refresh_token' => 'refresh-token-that-must-not-leak',
        'metadata' => ['account_secret' => 'metadata-that-must-not-leak'],
    ]);
    ProviderConfiguration::query()->where('provider', 'anica')->update(['client_id' => 'client-id-that-must-not-leak']);
    $plan = app(BackupPlanner::class)->plan($connection->load('credential'), CanonicalEntries::populatedList());

    $json = app(SnapshotSerializer::class)->serialize($connection, $plan, CarbonImmutable::parse('2026-11-27 03:00:00', 'UTC'));

    expect($json)->not->toContain('must-not-leak')
        ->and($json)->not->toContain(base64_encode('0123456789abcdef0123456789abcdef'))
        ->and(array_keys(json_decode($json, true, flags: JSON_THROW_ON_ERROR)))->toBe([
            'schema_version', 'provider', 'media_type', 'account_id', 'username', 'backup_version', 'created_at',
            'content_hash', 'hash_format_version', 'entry_count', 'change_summary', 'animelist',
        ]);
});

test('refuses to serialize an unchanged list because it has no snapshot', function () {
    $connection = Connection::factory()->create();
    $version = StoredVersions::store($connection, CanonicalEntries::populatedList(), 1);
    $connection->ensureList()->update(['current_version_id' => $version->id]);
    $plan = app(BackupPlanner::class)->plan($connection, CanonicalEntries::populatedList());

    expect(fn () => app(SnapshotSerializer::class)->serialize($connection, $plan, now()))
        ->toThrow(LogicException::class, 'creates no version');
});
