<?php

use App\Backup\CanonicalEntry;
use App\Backup\ContentHasher;
use App\Backup\ListCanonicalizer;
use App\Integrations\Enums\ListField;
use App\Integrations\MyAnimeList\MyAnimeListEntryFormat;
use App\Integrations\MyAnimeList\MyAnimeListEntryMapper;
use Tests\Support\MyAnimeListFixtures;

/**
 * Get the canonical entry a backup makes of a MyAnimeList list entry.
 *
 * @param  array<string, mixed>  $overrides  Dotted paths of the API's element to replace, for example ['list_status.score' => 9].
 */
function canonicalMyAnimeListEntry(array $overrides = []): CanonicalEntry
{
    $entry = (new MyAnimeListEntryMapper)->map(MyAnimeListFixtures::entry(20, $overrides));

    return (new ListCanonicalizer)->entry(new MyAnimeListEntryFormat, $entry);
}

test('exports an entry as one flat record in the names of the API', function () {
    expect(canonicalMyAnimeListEntry()->toArray())->toBe([
        'provider_anime_id' => '20',
        'title' => 'Anime 20',
        'alternative_titles' => ['synonyms' => [], 'en' => 'Anime 20 English', 'ja' => 'アニメ 20'],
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
        'tags' => ['comfort', 'favorite'],
        'comments' => 'Loved it',
        'start_date' => '2026-01-05',
        'finish_date' => '2026-03-20',
        'updated_at' => '2026-11-01T10:00:00+00:00',
    ]);
});

test('reads a score of 0 as no score and an episode count of 0 as an unknown total', function () {
    $entry = canonicalMyAnimeListEntry(['list_status.score' => 0, 'node.num_episodes' => 0]);

    expect($entry->fields['score'])->toBeNull()
        ->and($entry->fields['num_episodes'])->toBeNull();
});

test('keeps a date as MyAnimeList wrote it, even when it stops at the month or the year', function (string $date) {
    expect(canonicalMyAnimeListEntry(['list_status.start_date' => $date])->fields['start_date'])->toBe($date);
})->with([
    'a full date' => '2017-05-23',
    'a month' => '2017-05',
    'a year' => '2017',
]);

test('rejects a date that MyAnimeList does not write', function () {
    expect(fn () => (new MyAnimeListEntryFormat)->normalize(['start_date' => 'May 2017']))
        ->toThrow(InvalidArgumentException::class);
});

test('writes an empty text as no text at all', function () {
    $entry = canonicalMyAnimeListEntry(['list_status.comments' => '', 'node.alternative_titles' => ['synonyms' => ['', 'Naruto TV'], 'en' => '', 'ja' => null]]);

    expect($entry->fields['comments'])->toBeNull()
        ->and($entry->fields['alternative_titles'])->toBe(['synonyms' => ['Naruto TV'], 'en' => null, 'ja' => null]);
});

test('is satisfied by a record it has already normalized', function () {
    $format = new MyAnimeListEntryFormat;
    $fields = canonicalMyAnimeListEntry(['list_status.score' => 0])->fields;

    expect($format->normalize($fields))->toBe($fields);
});

test('compares the account\'s own data and nothing about the anime', function () {
    expect(array_keys((new ContentHasher)->comparedFields(canonicalMyAnimeListEntry())))->toBe([
        'comments',
        'finish_date',
        'is_rewatching',
        'num_episodes_watched',
        'num_times_rewatched',
        'priority',
        'rewatch_value',
        'score',
        'start_date',
        'status',
        'tags',
    ]);
});

test('detects a change to each of the account\'s own fields', function (array $overrides) {
    $hasher = new ContentHasher;

    expect($hasher->hashInput(canonicalMyAnimeListEntry($overrides)))->not->toBe($hasher->hashInput(canonicalMyAnimeListEntry()));
})->with([
    'status' => [['list_status.status' => 'watching']],
    'score' => [['list_status.score' => 9]],
    'watched count' => [['list_status.num_episodes_watched' => 11]],
    'rewatching flag' => [['list_status.is_rewatching' => true]],
    'times rewatched' => [['list_status.num_times_rewatched' => 2]],
    'priority' => [['list_status.priority' => 0]],
    'rewatch value' => [['list_status.rewatch_value' => 5]],
    'a tag added' => [['list_status.tags' => ['favorite', 'comfort', 'classic']]],
    'a tag removed' => [['list_status.tags' => ['favorite']]],
    'comments' => [['list_status.comments' => 'Loved it twice']],
    'start date' => [['list_status.start_date' => '2026-01-06']],
    'finish date' => [['list_status.finish_date' => '2026-03']],
]);

test('ignores the details of the anime and the time MyAnimeList updated the entry', function (array $overrides) {
    $hasher = new ContentHasher;

    expect($hasher->hashInput(canonicalMyAnimeListEntry($overrides)))->toBe($hasher->hashInput(canonicalMyAnimeListEntry()));
})->with([
    'a renamed anime' => [['node.title' => 'Renamed']],
    'new alternative titles' => [['node.alternative_titles' => ['synonyms' => ['Other'], 'en' => 'Other', 'ja' => 'その他']]],
    'a different type' => [['node.media_type' => 'movie']],
    'whether the anime is still airing' => [['node.status' => 'currently_airing']],
    'a new episode count' => [['node.num_episodes' => 24]],
    'a different adult rating' => [['node.nsfw' => 'black']],
    'a later update' => [['list_status.updated_at' => '2026-12-31T00:00:00+00:00']],
]);

test('does not see the order the tags arrive in', function () {
    $hasher = new ContentHasher;

    $reordered = canonicalMyAnimeListEntry(['list_status.tags' => ['comfort', 'favorite']]);

    expect($hasher->hashInput($reordered))->toBe($hasher->hashInput(canonicalMyAnimeListEntry()));
});

test('finds the list fields under the names MyAnimeList gives them', function () {
    $format = new MyAnimeListEntryFormat;

    expect(collect(ListField::cases())->mapWithKeys(fn (ListField $field) => [$field->value => $format->path($field)])->all())->toBe([
        'status' => 'status',
        'score' => 'score',
        'episodes_watched' => 'num_episodes_watched',
        'episodes_total' => 'num_episodes',
        'chapters_read' => null,
        'chapters_total' => null,
        'volumes_read' => null,
        'volumes_total' => null,
        'started_at' => 'start_date',
        'completed_at' => 'finish_date',
        'notes' => 'comments',
    ]);
});

test('declares only details that its own record holds', function () {
    $format = new MyAnimeListEntryFormat;
    $fields = canonicalMyAnimeListEntry()->fields;

    foreach ([...array_keys($format->personalDetails()), ...array_keys($format->mediaDetails())] as $path) {
        expect(data_get($fields, $path, 'missing'))->not->toBe('missing');
    }
});
