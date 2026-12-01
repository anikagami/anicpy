<?php

use App\Backup\ContentHasher;
use Carbon\CarbonImmutable;
use Tests\Support\CanonicalEntries;

test('compares the account\'s own fields: its status, score, progress, dates, watched episodes, note and reminder', function () {
    expect((new ContentHasher)->comparedFields(CanonicalEntries::watching()))->toBe([
        'completed_at' => null,
        'episodes_watched' => 3,
        'notes' => 'Rewatching',
        'reminder' => ['remind_at' => '2026-12-01T09:00:00.000000Z', 'when_finished' => false],
        'score' => '8.50',
        'started_at' => '2026-11-01',
        'status' => 'watching',
        'watched_episode_numbers' => [1, 2, 3],
    ]);
});

test('ignores the titles, the details of the anime and the time a note was edited', function (array $overrides) {
    $hasher = new ContentHasher;

    expect($hasher->hashInput(CanonicalEntries::watching($overrides)))->toBe($hasher->hashInput(CanonicalEntries::watching()));
})->with([
    'a renamed anime' => [['title' => 'Cowboy Bebop (Remastered)']],
    'a new total episode count' => [['episodesTotal' => 26]],
    'alternative titles' => [['titleEnglish' => 'Cowboy Bebop (English)', 'titleJapanese' => 'カウボーイビバップ']],
    'a different type' => [['type' => 'movie']],
    'a different airing status' => [['airingStatus' => 'airing']],
    'the adult content flag' => [['isNsfw' => true]],
    'different external IDs' => [['anilistId' => '99', 'myanimelistId' => '100']],
    'a different reported episode count' => [['reportedEpisodeCount' => 99]],
    'a later note edit time' => [['noteUpdatedAt' => '2026-12-31T00:00:00.000000Z']],
]);

test('detects a change to each personal field', function (array $overrides) {
    $hasher = new ContentHasher;

    expect($hasher->hashInput(CanonicalEntries::watching($overrides)))->not->toBe($hasher->hashInput(CanonicalEntries::watching()));
})->with([
    'status' => [['status' => 'completed']],
    'score' => [['score' => 9.0]],
    'watched count' => [['episodesWatched' => 4]],
    'start date' => [['startedAt' => CarbonImmutable::parse('2026-11-02', 'UTC')]],
    'completion date' => [['completedAt' => CarbonImmutable::parse('2026-11-20', 'UTC')]],
    'note' => [['notes' => 'Finished']],
    'removed note' => [['notes' => null]],
    'reminder' => [['reminder' => ['remind_at' => null, 'when_finished' => true]]],
    'removed reminder' => [['reminder' => null]],
]);

test('detects a different episode watched even when the count is the same', function (array $before, array $after) {
    $hasher = new ContentHasher;

    $first = CanonicalEntries::watching(['episodesWatched' => count($before), 'watchedEpisodeNumbers' => $before]);
    $second = CanonicalEntries::watching(['episodesWatched' => count($after), 'watchedEpisodeNumbers' => $after]);

    expect($hasher->hashInput($second))->not->toBe($hasher->hashInput($first));
})->with([
    'episodes from the start' => [[1, 2], [1, 3]],
    'episodes of a later season' => [[13, 15, 16], [13, 15, 17]],
]);

test('does not see the order the watched episode numbers arrive in', function () {
    $hasher = new ContentHasher;

    $sorted = CanonicalEntries::watching(['watchedEpisodeNumbers' => [13, 15, 16]]);
    $shuffled = CanonicalEntries::watching(['watchedEpisodeNumbers' => [16, 13, 15]]);

    expect($hasher->hashInput($shuffled))->toBe($hasher->hashInput($sorted));
});

test('tells apart two anime that share the same personal record', function () {
    $hasher = new ContentHasher;

    expect($hasher->hashInput(CanonicalEntries::watching(['providerMediaId' => '2'])))->not->toBe($hasher->hashInput(CanonicalEntries::watching()));
});

test('writes the hash input as compact JSON that keeps slashes and Unicode as they are', function () {
    $entry = CanonicalEntries::watching([
        'status' => null,
        'score' => null,
        'episodesWatched' => 0,
        'startedAt' => null,
        'notes' => '進撃/Attack',
        'watchedEpisodeNumbers' => [],
        'reminder' => null,
    ]);

    expect((new ContentHasher)->hashInput($entry))->toBe(
        '{"fields":{"completed_at":null,"episodes_watched":0,"notes":"進撃/Attack","reminder":null,"score":null,"started_at":null,"status":null,"watched_episode_numbers":[]},"provider_anime_id":"1"}',
    );
});

test('hashes an entry with SHA-256 of its hash input', function () {
    $entry = CanonicalEntries::watching([
        'status' => null,
        'score' => null,
        'episodesWatched' => 0,
        'startedAt' => null,
        'notes' => '進撃/Attack',
        'watchedEpisodeNumbers' => [],
        'reminder' => null,
    ]);

    expect((new ContentHasher)->entryHash($entry))->toBe('ceb62d17e5efece83c0792ca9f9f55ffb63f8066adabcbe53c672e8c98657c62');
});

test('hashes a list from its entry hashes whatever order they are given in', function () {
    $hasher = new ContentHasher;
    $entryHashes = ['1' => str_repeat('a', 64), '10' => str_repeat('b', 64), '9' => str_repeat('c', 64)];

    expect($hasher->contentHash(array_reverse($entryHashes, preserve_keys: true)))->toBe($hasher->contentHash($entryHashes));
});

test('hashes a list from the IDs and hashes of its entries and the format version', function () {
    $entryHash = 'ceb62d17e5efece83c0792ca9f9f55ffb63f8066adabcbe53c672e8c98657c62';

    expect((new ContentHasher)->contentHash(['1' => $entryHash]))->toBe('f3a8e40d289173d79c867472f35da8183dfcfcd8c1299a65c5e491979c349646')
        ->and((new ContentHasher)->contentHash([]))->toBe('5144223b3c4e5f32408b71dc05d97eb2b54f99c95b6643ee06d2b0ad48afc85b');
});

test('does not mistake two lists for one another when the same hashes belong to different anime', function () {
    $hasher = new ContentHasher;
    $entryHash = str_repeat('a', 64);

    expect($hasher->contentHash(['1' => $entryHash]))->not->toBe($hasher->contentHash(['2' => $entryHash]));
});
