<?php

use App\Backup\CanonicalEntry;
use App\Backup\ListCanonicalizer;
use App\Integrations\Anica\AnicaEntryFormat;
use App\Integrations\Data\MediaEntry;
use App\Integrations\Data\MediaList;
use Carbon\CarbonImmutable;
use Tests\Support\CanonicalEntries;

/**
 * Get Anica's record for an entry, from the fields it is built with.
 *
 * @param  array<string, mixed>  $fields
 */
function anicaEntry(string $id, string $title, array $fields = []): MediaEntry
{
    return new MediaEntry($id, $title, $fields);
}

test('puts the entries in order of provider ID however the provider ordered them', function () {
    $list = new MediaList([
        anicaEntry('9', 'Nine'),
        anicaEntry('10', 'Ten'),
        anicaEntry('2', 'Two'),
    ]);

    $canonical = (new ListCanonicalizer)->canonicalize(new AnicaEntryFormat, $list);

    expect(array_map(fn (CanonicalEntry $entry) => $entry->providerMediaId, $canonical->entries))->toBe(['10', '2', '9']);
});

test('gives equivalent values one canonical form', function () {
    $canonicalizer = new ListCanonicalizer;

    $first = $canonicalizer->entry(new AnicaEntryFormat, anicaEntry('1', 'Cowboy Bebop', [
        'status' => '',
        'score' => 8,
        'started_at' => CarbonImmutable::parse('2026-11-01 00:00:00', 'UTC'),
        'completed_at' => CarbonImmutable::parse('2026-11-20 00:00:00', 'UTC'),
        'note' => ['body' => '', 'updated_at' => null],
    ]));
    $second = $canonicalizer->entry(new AnicaEntryFormat, anicaEntry('1', 'Cowboy Bebop', [
        'status' => null,
        'score' => 7.999,
        'started_at' => CarbonImmutable::parse('2026-11-01 17:45:09', 'UTC'),
        'completed_at' => CarbonImmutable::parse('2026-11-20 23:59:59', 'UTC'),
        'note' => null,
    ]));

    expect($first)->toEqual($second)
        ->and($first->toArray())->toMatchArray([
            'status' => null,
            'score' => '8.00',
            'started_at' => '2026-11-01',
            'completed_at' => '2026-11-20',
            'note' => null,
        ]);
});

test('rounds a score to the two places the list stores', function (float $score, string $expected) {
    $entry = (new ListCanonicalizer)->entry(new AnicaEntryFormat, anicaEntry('1', 'Title', ['score' => $score]));

    expect($entry->fields['score'])->toBe($expected);
})->with([
    'a whole number' => [9.0, '9.00'],
    'one decimal' => [8.5, '8.50'],
    'a third decimal that rounds up' => [7.455, '7.46'],
    'a third decimal that rounds down' => [7.454, '7.45'],
    'zero' => [0.0, '0.00'],
]);

test('keeps a date as the calendar day it was recorded for', function () {
    $entry = (new ListCanonicalizer)->entry(new AnicaEntryFormat, anicaEntry('1', 'Title', [
        'started_at' => CarbonImmutable::parse('2026-11-01 23:30:00', 'Asia/Jakarta'),
    ]));

    expect($entry->fields['started_at'])->toBe('2026-11-01');
});

test('sorts the watched episode numbers so that their order means nothing', function () {
    $canonicalizer = new ListCanonicalizer;

    $entry = $canonicalizer->entry(new AnicaEntryFormat, anicaEntry('1', 'Title', ['watched_episode_numbers' => [15, 13, 16, 2]]));
    $reordered = $canonicalizer->entry(new AnicaEntryFormat, anicaEntry('1', 'Title', ['watched_episode_numbers' => [2, 16, 13, 15]]));

    expect($entry->fields['watched_episode_numbers'])->toBe([2, 13, 15, 16])
        ->and($reordered)->toEqual($entry);
});

test('writes the keys of a reminder in one order and treats an empty time as no time', function () {
    $entry = (new ListCanonicalizer)->entry(new AnicaEntryFormat, anicaEntry('1', 'Title', [
        'reminder' => ['when_finished' => true, 'remind_at' => ''],
    ]));

    expect($entry->fields['reminder'])->toBe(['remind_at' => null, 'when_finished' => true])
        ->and(array_keys($entry->fields['reminder']))->toBe(['remind_at', 'when_finished']);
});

test('exports an entry as one flat record', function () {
    $entry = (new ListCanonicalizer)->entry(new AnicaEntryFormat, anicaEntry('1', 'Cowboy Bebop', [
        'title_english' => 'Cowboy Bebop (English)',
        'type' => 'tv',
        'airing_status' => 'finished',
        'is_nsfw' => false,
        'anilist_id' => '1',
        'myanimelist_id' => '1',
        'episodes_total' => 24,
        'reported_episode_count' => 26,
        'status' => 'watching',
        'episodes_watched' => 3,
        'watched_episode_numbers' => [1, 2, 3],
        'note' => ['body' => 'Classic', 'updated_at' => '2026-11-27T08:53:35Z'],
        'reminder' => ['remind_at' => null, 'when_finished' => true],
    ]));

    expect($entry->toArray())->toBe([
        'provider_anime_id' => '1',
        'title' => 'Cowboy Bebop',
        'title_english' => 'Cowboy Bebop (English)',
        'title_japanese' => null,
        'type' => 'tv',
        'airing_status' => 'finished',
        'is_nsfw' => false,
        'anilist_id' => '1',
        'myanimelist_id' => '1',
        'episodes_total' => 24,
        'reported_episode_count' => 26,
        'status' => 'watching',
        'score' => null,
        'episodes_watched' => 3,
        'started_at' => null,
        'completed_at' => null,
        'watched_episode_numbers' => [1, 2, 3],
        'note' => ['body' => 'Classic', 'updated_at' => '2026-11-27T08:53:35Z'],
        'reminder' => ['remind_at' => null, 'when_finished' => true],
    ]);
});

test('exports an entry without a note as no note at all', function () {
    $entry = (new ListCanonicalizer)->entry(new AnicaEntryFormat, anicaEntry('1', 'Title', ['note' => ['body' => '', 'updated_at' => null]]));

    expect($entry->toArray()['note'])->toBeNull();
});

test('finds an entry of a canonical list by provider ID', function () {
    $list = (new ListCanonicalizer)->canonicalize(new AnicaEntryFormat, new MediaList([anicaEntry('7', 'Seven')]));

    expect($list->entry('7')?->title)->toBe('Seven')
        ->and($list->entry('8'))->toBeNull()
        ->and($list)->toHaveCount(1);
});

test('rejects a set of entries that repeats a provider ID', function () {
    $canonicalizer = new ListCanonicalizer;

    expect(fn () => $canonicalizer->fromEntries([
        $canonicalizer->entry(new AnicaEntryFormat, anicaEntry('7', 'One')),
        $canonicalizer->entry(new AnicaEntryFormat, anicaEntry('7', 'Again')),
    ]))->toThrow(InvalidArgumentException::class, 'provider ID [7] more than once');
});

test('hashes a list under the current format version', function () {
    $list = (new ListCanonicalizer)->canonicalize(new AnicaEntryFormat, new MediaList([CanonicalEntries::animeEntry()]));

    expect($list->hashFormatVersion)->toBe(3)
        ->and($list->contentHash)->toHaveLength(64)
        ->and($list->hashOf($list->entries[0]))->toHaveLength(64);
});

test('gives a list the same hash whatever order the provider returned it in', function () {
    $canonicalizer = new ListCanonicalizer;
    $first = CanonicalEntries::animeEntry(['providerMediaId' => '1']);
    $second = CanonicalEntries::animeEntry(['providerMediaId' => '2', 'title' => 'Trigun']);

    $ascending = $canonicalizer->canonicalize(new AnicaEntryFormat, new MediaList([$first, $second]));
    $descending = $canonicalizer->canonicalize(new AnicaEntryFormat, new MediaList([$second, $first]));

    expect($descending->contentHash)->toBe($ascending->contentHash);
});

test('changes the list hash when an entry is added, removed or changed', function (array $entries) {
    $canonicalizer = new ListCanonicalizer;
    $original = $canonicalizer->canonicalize(new AnicaEntryFormat, new MediaList([
        CanonicalEntries::animeEntry(['providerMediaId' => '1']),
        CanonicalEntries::animeEntry(['providerMediaId' => '2']),
    ]));

    $changed = $canonicalizer->canonicalize(new AnicaEntryFormat, new MediaList($entries));

    expect($changed->contentHash)->not->toBe($original->contentHash);
})->with([
    'an added entry' => [[
        CanonicalEntries::animeEntry(['providerMediaId' => '1']),
        CanonicalEntries::animeEntry(['providerMediaId' => '2']),
        CanonicalEntries::animeEntry(['providerMediaId' => '3']),
    ]],
    'a removed entry' => [[
        CanonicalEntries::animeEntry(['providerMediaId' => '1']),
    ]],
    'a changed entry' => [[
        CanonicalEntries::animeEntry(['providerMediaId' => '1']),
        CanonicalEntries::animeEntry(['providerMediaId' => '2', 'episodesWatched' => 4]),
    ]],
]);

test('leaves the list hash alone when only the details of the anime change', function () {
    $canonicalizer = new ListCanonicalizer;

    $before = $canonicalizer->canonicalize(new AnicaEntryFormat, new MediaList([CanonicalEntries::animeEntry()]));
    $after = $canonicalizer->canonicalize(new AnicaEntryFormat, new MediaList([CanonicalEntries::animeEntry([
        'title' => 'Renamed',
        'episodesTotal' => 26,
        'airingStatus' => 'airing',
    ])]));

    expect($after->contentHash)->toBe($before->contentHash);
});

test('hashes an empty list as a complete list of its own', function () {
    $empty = (new ListCanonicalizer)->canonicalize(new AnicaEntryFormat, new MediaList);

    expect($empty)->toHaveCount(0)
        ->and($empty->contentHash)->toBe('5144223b3c4e5f32408b71dc05d97eb2b54f99c95b6643ee06d2b0ad48afc85b');
});
