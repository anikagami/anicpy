<?php

use App\Integrations\Anica\AnicaEntryMapper;
use App\Integrations\Exceptions\ProviderException;
use Illuminate\Support\Arr;
use Tests\Support\AnicaFixtures;

test('maps a list entry to one flat record', function () {
    $entry = app(AnicaEntryMapper::class)->map(AnicaFixtures::listEntry());

    expect($entry->providerMediaId)->toBe('1')
        ->and($entry->title)->toBe('Cowboy Bebop (romanized)')
        ->and($entry->fields['status'])->toBe('watching')
        ->and($entry->fields['episodes_watched'])->toBe(3)
        ->and($entry->fields['started_at'])->toBe('2026-11-01')
        ->and($entry->fields['completed_at'])->toBeNull()
        ->and($entry->fields['note']['body'])->toBe('Rewatching the classics')
        ->and($entry->fields['score'])->toBeNull()
        ->and($entry->fields['episodes_total'])->toBe(24);
});

test('keeps the account\'s watched episodes, note and reminder and the details of the anime as flat fields', function () {
    $entry = app(AnicaEntryMapper::class)->map(AnicaFixtures::listEntry());

    expect($entry->fields['watched_episode_numbers'])->toBe([1, 2, 3])
        ->and($entry->fields['reminder'])->toBe(['remind_at' => '2026-12-01T09:00:00.000000Z', 'when_finished' => false])
        ->and($entry->fields['note']['body'])->toBe('Rewatching the classics')
        ->and($entry->fields['note']['updated_at'])->toBe('2026-11-27T08:53:35.578000Z')
        ->and($entry->title)->toBe('Cowboy Bebop (romanized)')
        ->and($entry->fields['title_english'])->toBe('Cowboy Bebop')
        ->and($entry->fields['title_japanese'])->toBe('カウボーイビバップ')
        ->and($entry->fields['type'])->toBe('tv')
        ->and($entry->fields['airing_status'])->toBe('finished')
        ->and($entry->fields['is_nsfw'])->toBeFalse()
        ->and($entry->fields['anilist_id'])->toBe('1')
        ->and($entry->fields['myanimelist_id'])->toBe('1')
        ->and($entry->fields['episodes_total'])->toBe(24)
        ->and($entry->fields['reported_episode_count'])->toBe(26);
});

test('takes the total from the episodes Anica has and only preserves the reported count', function () {
    $item = AnicaFixtures::listEntry();
    Arr::set($item, 'anime.episode_count', 12);
    Arr::set($item, 'anime.reported_ep_count', 13);

    $entry = app(AnicaEntryMapper::class)->map($item);

    expect($entry->fields['episodes_total'])->toBe(12)
        ->and($entry->fields['reported_episode_count'])->toBe(13);
});

test('leaves the total empty when Anica has no episode count, even if it has a reported one', function () {
    $item = AnicaFixtures::listEntry();
    Arr::set($item, 'anime.episode_count', null);
    Arr::set($item, 'anime.reported_ep_count', 13);

    $entry = app(AnicaEntryMapper::class)->map($item);

    expect($entry->fields['episodes_total'])->toBeNull()
        ->and($entry->fields['reported_episode_count'])->toBe(13);
});

test('displays the first available romanized, English or Japanese title, then the anime ID', function (array $titles, string $expected) {
    $item = AnicaFixtures::listEntry();
    Arr::set($item, 'anime.title', $titles);
    Arr::set($item, 'anime.id', 77);

    $entry = app(AnicaEntryMapper::class)->map($item);

    expect($entry->title)->toBe($expected);
})->with([
    'all three' => [['ro' => 'Romaji', 'en' => 'English', 'jp' => '日本語'], 'Romaji'],
    'English and Japanese' => [['ro' => null, 'en' => 'English', 'jp' => '日本語'], 'English'],
    'Japanese only' => [['ro' => null, 'en' => null, 'jp' => '日本語'], '日本語'],
    'blank titles are skipped' => [['ro' => '  ', 'en' => '', 'jp' => '日本語'], '日本語'],
    'none' => [['ro' => null, 'en' => null, 'jp' => null], '77'],
]);

test('maps the minimal entry of the API schema, whose optional values are all null', function () {
    $entry = app(AnicaEntryMapper::class)->map([
        'anime' => [
            'id' => 1,
            'title' => ['en' => null, 'ro' => null, 'jp' => null],
            'type' => 'tv',
            'status' => 'unknown',
            'reported_ep_count' => null,
            'episode_count' => null,
            'is_nsfw' => true,
            'external_ids' => ['myanimelist' => null, 'anilist' => null],
        ],
        'status' => 'watching',
        'started_watching_on' => null,
        'completed_watching_on' => null,
        'watched_episodes' => 1,
        'watched_episode_numbers' => [1],
        'reminder' => ['remind_at' => null, 'when_finished' => true],
        'note' => ['body' => 'string', 'updated_at' => '2026-11-27T08:53:35.578Z'],
    ]);

    expect($entry->title)->toBe('1')
        ->and($entry->fields['started_at'])->toBeNull()
        ->and($entry->fields['completed_at'])->toBeNull()
        ->and($entry->fields['reminder'])->toBe(['remind_at' => null, 'when_finished' => true])
        ->and($entry->fields['anilist_id'])->toBeNull()
        ->and($entry->fields['myanimelist_id'])->toBeNull()
        ->and($entry->fields['is_nsfw'])->toBeTrue();
});

test('maps an entry without a reminder or note, whether Anica sends null or omits them', function (callable $withoutExtras) {
    $item = $withoutExtras(AnicaFixtures::listEntry());

    $entry = app(AnicaEntryMapper::class)->map($item);

    expect($entry->fields['note'])->toBeNull()
        ->and($entry->fields['reminder'])->toBeNull();
})->with([
    'null objects' => [fn (array $item) => [...$item, 'reminder' => null, 'note' => null]],
    'omitted objects' => [fn (array $item) => Arr::except($item, ['reminder', 'note'])],
]);

test('preserves the individual watched episode numbers apart from the count and sorts them numerically', function () {
    $item = AnicaFixtures::listEntry();
    Arr::set($item, 'watched_episodes', 2);
    Arr::set($item, 'watched_episode_numbers', [10, 3, 1]);

    $entry = app(AnicaEntryMapper::class)->map($item);

    expect($entry->fields['episodes_watched'])->toBe(2)
        ->and($entry->fields['watched_episode_numbers'])->toBe([1, 3, 10]);
});

test('shows progress from the watched count whichever episodes were watched', function (array $numbers) {
    $item = AnicaFixtures::listEntry();
    Arr::set($item, 'anime.episode_count', 13);
    Arr::set($item, 'watched_episodes', count($numbers));
    Arr::set($item, 'watched_episode_numbers', $numbers);

    $entry = app(AnicaEntryMapper::class)->map($item);

    expect($entry->fields['episodes_watched'])->toBe(count($numbers))
        ->and($entry->fields['episodes_total'])->toBe(13)
        ->and($entry->fields['watched_episode_numbers'])->toBe($numbers);
})->with([
    'a later season numbered from 13' => [[13, 15, 16]],
    'episodes with gaps' => [[1, 3, 7]],
    'absolute numbering' => [[1001, 1003]],
    'a prologue episode' => [[0, 1, 2]],
    'nothing watched' => [[]],
]);

test('a different watched episode is a different personal record even when the count is the same', function () {
    $watched = AnicaFixtures::listEntry();
    Arr::set($watched, 'watched_episodes', 3);
    Arr::set($watched, 'watched_episode_numbers', [13, 15, 16]);
    $changed = $watched;
    Arr::set($changed, 'watched_episode_numbers', [13, 15, 17]);

    $before = app(AnicaEntryMapper::class)->map($watched);
    $after = app(AnicaEntryMapper::class)->map($changed);

    expect($after->fields['episodes_watched'])->toBe($before->fields['episodes_watched'])
        ->and($after->fields['watched_episode_numbers'])->not->toBe($before->fields['watched_episode_numbers'])
        ->and($after->fields['watched_episode_numbers'])->toBe([13, 15, 17]);
});

test('reads dates as calendar days so that a time of day never shifts them', function (string $value) {
    $item = AnicaFixtures::listEntry();
    Arr::set($item, 'completed_watching_on', $value);

    $entry = app(AnicaEntryMapper::class)->map($item);

    expect($entry->fields['completed_at'])->toBe('2026-11-20');
})->with([
    'plain date' => ['2026-11-20'],
    'UTC timestamp' => ['2026-11-20T23:30:00.000000Z'],
    'offset timestamp' => ['2026-11-20T00:15:00+09:00'],
]);

test('keeps a reminder that fires when the show is finished and has no time', function () {
    $item = AnicaFixtures::listEntry();
    Arr::set($item, 'reminder', ['remind_at' => null, 'when_finished' => true]);

    $entry = app(AnicaEntryMapper::class)->map($item);

    expect($entry->fields['reminder'])->toBe(['remind_at' => null, 'when_finished' => true]);
});

test('rejects an entry that is missing data or holds a value of the wrong type', function (callable $break, string $field) {
    $item = $break(AnicaFixtures::listEntry());

    expect(fn () => app(AnicaEntryMapper::class)->map($item))
        ->toThrow(ProviderException::class, "Anica returned a list entry with an invalid {$field}.");
})->with([
    'no anime' => [fn (array $item) => Arr::except($item, 'anime'), 'anime'],
    'no anime ID' => [fn (array $item) => Arr::except($item, 'anime.id'), 'anime.id'],
    'blank anime ID' => [fn (array $item) => data_set($item, 'anime.id', ' '), 'anime.id'],
    'array anime ID' => [fn (array $item) => data_set($item, 'anime.id', [1]), 'anime.id'],
    'no watched count' => [fn (array $item) => Arr::except($item, 'watched_episodes'), 'watched_episodes'],
    'text watched count' => [fn (array $item) => data_set($item, 'watched_episodes', '3'), 'watched_episodes'],
    'negative watched count' => [fn (array $item) => data_set($item, 'watched_episodes', -1), 'watched_episodes'],
    'text episode number' => [fn (array $item) => data_set($item, 'watched_episode_numbers', [1, '2']), 'watched_episode_numbers'],
    'keyed episode numbers' => [fn (array $item) => data_set($item, 'watched_episode_numbers', ['a' => 1]), 'watched_episode_numbers'],
    'impossible date' => [fn (array $item) => data_set($item, 'started_watching_on', '2026-02-30'), 'started_watching_on'],
    'impossible month' => [fn (array $item) => data_set($item, 'started_watching_on', '2026-13-01'), 'started_watching_on'],
    'month zero' => [fn (array $item) => data_set($item, 'completed_watching_on', '2026-00-10'), 'completed_watching_on'],
    'impossible day' => [fn (array $item) => data_set($item, 'completed_watching_on', '2026-04-31'), 'completed_watching_on'],
    'unparseable date' => [fn (array $item) => data_set($item, 'completed_watching_on', 'yesterday'), 'completed_watching_on'],
    'text NSFW flag' => [fn (array $item) => data_set($item, 'anime.is_nsfw', 'yes'), 'anime.is_nsfw'],
    'text reminder flag' => [fn (array $item) => data_set($item, 'reminder.when_finished', 'yes'), 'reminder.when_finished'],
    'numeric note body' => [fn (array $item) => data_set($item, 'note.body', 5), 'note.body'],
    'text note' => [fn (array $item) => data_set($item, 'note', 'text'), 'note'],
]);

test('rejects an entry that is not an object', function () {
    expect(fn () => app(AnicaEntryMapper::class)->map('not an entry'))
        ->toThrow(ProviderException::class, 'Anica returned a list entry with an invalid entry.');
});
