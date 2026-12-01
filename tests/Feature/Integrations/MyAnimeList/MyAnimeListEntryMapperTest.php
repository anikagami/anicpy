<?php

use App\Integrations\Data\MediaEntry;
use App\Integrations\Exceptions\ProviderException;
use App\Integrations\MyAnimeList\MyAnimeListEntryMapper;
use Tests\Support\MyAnimeListFixtures;

test('maps the anime and the personal data of an entry to one flat record in the names of the API', function () {
    $entry = (new MyAnimeListEntryMapper)->map(MyAnimeListFixtures::entry(32301));

    expect($entry)->toBeInstanceOf(MediaEntry::class)
        ->and($entry->providerMediaId)->toBe('32301')
        ->and($entry->title)->toBe('Anime 32301')
        ->and($entry->fields)->toBe([
            'alternative_titles' => ['synonyms' => [], 'en' => 'Anime 32301 English', 'ja' => 'アニメ 32301'],
            'media_type' => 'tv',
            'num_episodes' => 12,
            'nsfw' => 'white',
            'status' => 'completed',
            'score' => 8,
            'num_episodes_watched' => 12,
            'is_rewatching' => false,
            'num_times_rewatched' => 1,
            'priority' => 2,
            'rewatch_value' => 4,
            'tags' => ['favorite', 'comfort'],
            'comments' => 'Loved it',
            'start_date' => '2026-01-05',
            'finish_date' => '2026-03-20',
            'updated_at' => '2026-11-01T10:00:00+00:00',
        ]);
});

test('keeps a score of 0 and a count of 0 as MyAnimeList sends them, for the entry format to read', function () {
    $entry = (new MyAnimeListEntryMapper)->map(MyAnimeListFixtures::entry(1, ['list_status.score' => 0, 'node.num_episodes' => 0]));

    expect($entry->fields['score'])->toBe(0)
        ->and($entry->fields['num_episodes'])->toBe(0);
});

test('leaves out what MyAnimeList omits', function () {
    $item = MyAnimeListFixtures::entry(1);
    unset(
        $item['node']['alternative_titles'], $item['node']['num_episodes'], $item['node']['nsfw'],
        $item['list_status']['start_date'], $item['list_status']['finish_date'], $item['list_status']['comments'],
        $item['list_status']['is_rewatching'], $item['list_status']['num_times_rewatched'], $item['list_status']['priority'],
        $item['list_status']['rewatch_value'], $item['list_status']['tags'], $item['list_status']['updated_at'],
    );

    $entry = (new MyAnimeListEntryMapper)->map($item);

    expect($entry->fields['alternative_titles'])->toBeNull()
        ->and($entry->fields['num_episodes'])->toBeNull()
        ->and($entry->fields['nsfw'])->toBeNull()
        ->and($entry->fields['start_date'])->toBeNull()
        ->and($entry->fields['finish_date'])->toBeNull()
        ->and($entry->fields['comments'])->toBeNull()
        ->and($entry->fields['is_rewatching'])->toBeNull()
        ->and($entry->fields['num_times_rewatched'])->toBeNull()
        ->and($entry->fields['priority'])->toBeNull()
        ->and($entry->fields['rewatch_value'])->toBeNull()
        ->and($entry->fields['updated_at'])->toBeNull()
        ->and($entry->fields['tags'])->toBe([]);
});

test('uses the anime ID as the title when MyAnimeList sends none', function () {
    $item = MyAnimeListFixtures::entry(77);
    unset($item['node']['title']);

    expect((new MyAnimeListEntryMapper)->map($item)->title)->toBe('77');
});

test('keeps a date that stops at the month or the year exactly as MyAnimeList wrote it', function (string $date) {
    $entry = (new MyAnimeListEntryMapper)->map(MyAnimeListFixtures::entry(1, ['list_status.start_date' => $date]));

    expect($entry->fields['start_date'])->toBe($date);
})->with([
    'a full date' => '2017-05-23',
    'a month' => '2017-05',
    'a year' => '2017',
]);

test('keeps the status of the account\'s own entry and leaves out whether the anime is still airing', function () {
    $entry = (new MyAnimeListEntryMapper)->map(MyAnimeListFixtures::entry(1, ['node.status' => 'currently_airing', 'list_status.status' => 'on_hold']));

    expect($entry->fields['status'])->toBe('on_hold')
        ->and($entry->fields)->not->toHaveKey('airing_status');
});

test('rejects an entry as a whole when it does not have the expected shape', function (string $path, mixed $value, string $field) {
    $item = MyAnimeListFixtures::entry(1, [$path => $value]);

    expect(fn () => (new MyAnimeListEntryMapper)->map($item))
        ->toThrow(ProviderException::class, "MyAnimeList returned a list entry with an invalid {$field}.");
})->with([
    'an anime ID that is a list' => ['node.id', [1], 'id'],
    'a title that is a number' => ['node.title', 5, 'title'],
    'alternative titles that are text' => ['node.alternative_titles', 'English', 'alternative_titles'],
    'synonyms that are text' => ['node.alternative_titles.synonyms', 'Other', 'alternative_titles.synonyms'],
    'a negative episode count' => ['node.num_episodes', -1, 'num_episodes'],
    'an adult rating that is a number' => ['node.nsfw', 1, 'nsfw'],
    'a score above 10' => ['list_status.score', 11, 'list_status.score'],
    'a score that is text' => ['list_status.score', '8', 'list_status.score'],
    'a watched count that is text' => ['list_status.num_episodes_watched', '3', 'list_status.num_episodes_watched'],
    'a rewatching flag that is text' => ['list_status.is_rewatching', 'yes', 'list_status.is_rewatching'],
    'a rewatch count that is text' => ['list_status.num_times_rewatched', '1', 'list_status.num_times_rewatched'],
    'a negative priority' => ['list_status.priority', -1, 'list_status.priority'],
    'a rewatch value that is text' => ['list_status.rewatch_value', 'high', 'list_status.rewatch_value'],
    'tags that are text' => ['list_status.tags', 'favorite', 'list_status.tags'],
    'a tag that is a number' => ['list_status.tags', ['favorite', 5], 'list_status.tags'],
    'a date that does not exist' => ['list_status.start_date', '2017-02-30', 'list_status.start_date'],
    'a date that is not a date' => ['list_status.finish_date', 'yesterday', 'list_status.finish_date'],
    'comments that are a list' => ['list_status.comments', ['a'], 'list_status.comments'],
    'an update time that is a number' => ['list_status.updated_at', 5, 'list_status.updated_at'],
]);

test('rejects an element that has no anime or no list status', function (string $key) {
    $item = MyAnimeListFixtures::entry(1);
    unset($item[$key]);

    expect(fn () => (new MyAnimeListEntryMapper)->map($item))
        ->toThrow(ProviderException::class, 'MyAnimeList returned a list entry with an invalid entry.');
})->with([
    'no anime' => ['node'],
    'no list status' => ['list_status'],
]);
