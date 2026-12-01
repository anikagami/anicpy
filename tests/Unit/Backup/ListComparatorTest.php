<?php

use App\Backup\CanonicalList;
use App\Backup\FieldChange;
use App\Backup\ListComparator;
use Carbon\CarbonImmutable;
use Tests\Support\CanonicalEntries;

test('reports no changes between identical lists', function () {
    $changes = (new ListComparator)->compare(
        CanonicalEntries::listOf([['providerMediaId' => '1'], ['providerMediaId' => '2']]),
        CanonicalEntries::listOf([['providerMediaId' => '1'], ['providerMediaId' => '2']]),
    );

    expect($changes->isEmpty())->toBeTrue()
        ->and($changes->summary())->toBe(['added' => 0, 'removed' => 0, 'updated' => 0]);
});

test('identifies added, removed and updated entries by provider ID', function () {
    $before = CanonicalEntries::listOf([
        ['providerMediaId' => '1'],
        ['providerMediaId' => '2', 'title' => 'Trigun'],
        ['providerMediaId' => '3', 'title' => 'Monster'],
    ]);
    $after = CanonicalEntries::listOf([
        ['providerMediaId' => '1'],
        ['providerMediaId' => '3', 'title' => 'Monster', 'status' => 'completed'],
        ['providerMediaId' => '4', 'title' => 'Berserk'],
    ]);

    $changes = (new ListComparator)->compare($before, $after);

    expect(array_map(fn ($entry) => $entry->providerMediaId, $changes->added))->toBe(['4'])
        ->and($changes->added[0]->title)->toBe('Berserk')
        ->and(array_map(fn ($entry) => $entry->providerMediaId, $changes->removed))->toBe(['2'])
        ->and($changes->removed[0]->title)->toBe('Trigun')
        ->and($changes->updated)->toHaveCount(1)
        ->and($changes->updated[0]->providerMediaId)->toBe('3')
        ->and($changes->updated[0]->title)->toBe('Monster')
        ->and($changes->summary())->toBe(['added' => 1, 'removed' => 1, 'updated' => 1]);
});

test('reports every entry as added when the older list is empty and as removed when the newer one is', function () {
    $populated = CanonicalEntries::listOf([['providerMediaId' => '1'], ['providerMediaId' => '2']]);
    $empty = CanonicalEntries::listOf([]);

    expect((new ListComparator)->compare($empty, $populated)->summary())->toBe(['added' => 2, 'removed' => 0, 'updated' => 0])
        ->and((new ListComparator)->compare($populated, $empty)->summary())->toBe(['added' => 0, 'removed' => 2, 'updated' => 0]);
});

test('keeps the value of each changed field before and after', function () {
    $before = CanonicalEntries::listOf([[]]);
    $after = CanonicalEntries::listOf([[
        'status' => 'completed',
        'score' => 9.0,
        'episodesWatched' => 24,
        'startedAt' => CarbonImmutable::parse('2026-11-02', 'UTC'),
        'completedAt' => CarbonImmutable::parse('2026-11-20', 'UTC'),
        'notes' => null,
    ]]);

    expect(CanonicalEntries::changedFields((new ListComparator)->compare($before, $after)))->toBe([
        'completed_at' => ['before' => null, 'after' => '2026-11-20'],
        'episodes_watched' => ['before' => 3, 'after' => 24],
        'notes' => ['before' => 'Rewatching', 'after' => null],
        'score' => ['before' => '8.50', 'after' => '9.00'],
        'started_at' => ['before' => '2026-11-01', 'after' => '2026-11-02'],
        'status' => ['before' => 'watching', 'after' => 'completed'],
    ]);
});

test('detects a different episode watched at the same count', function (array $before, array $after) {
    $changes = (new ListComparator)->compare(
        CanonicalEntries::listOf([['episodesWatched' => count($before), 'watchedEpisodeNumbers' => $before]]),
        CanonicalEntries::listOf([['episodesWatched' => count($after), 'watchedEpisodeNumbers' => $after]]),
    );

    expect(CanonicalEntries::changedFields($changes))->toBe([
        'watched_episode_numbers' => ['before' => $before, 'after' => $after],
    ]);
})->with([
    'episodes from the start' => [[1, 2], [1, 3]],
    'episodes of a later season' => [[13, 15, 16], [13, 15, 17]],
]);

test('detects a changed count when the episode numbers are the same', function () {
    $changes = (new ListComparator)->compare(
        CanonicalEntries::listOf([['episodesWatched' => 3, 'watchedEpisodeNumbers' => [13, 15, 16]]]),
        CanonicalEntries::listOf([['episodesWatched' => 12, 'watchedEpisodeNumbers' => [13, 15, 16]]]),
    );

    expect(CanonicalEntries::changedFields($changes))->toBe(['episodes_watched' => ['before' => 3, 'after' => 12]]);
});

test('detects a note edit and a reminder edit on their own', function () {
    $original = [['reminder' => ['remind_at' => '2026-12-01T09:00:00.000000Z', 'when_finished' => false]]];

    $noteEdit = (new ListComparator)->compare(CanonicalEntries::listOf($original), CanonicalEntries::listOf([array_merge($original[0], ['notes' => 'New note'])]));
    $reminderEdit = (new ListComparator)->compare(CanonicalEntries::listOf($original), CanonicalEntries::listOf([
        ['reminder' => ['remind_at' => null, 'when_finished' => true]],
    ]));

    expect(CanonicalEntries::changedFields($noteEdit))->toBe(['notes' => ['before' => 'Rewatching', 'after' => 'New note']])
        ->and(CanonicalEntries::changedFields($reminderEdit))->toBe(['reminder' => [
            'before' => ['remind_at' => '2026-12-01T09:00:00.000000Z', 'when_finished' => false],
            'after' => ['remind_at' => null, 'when_finished' => true],
        ]]);
});

test('does not report a reordered list, reordered episode numbers or equivalent values as changes', function () {
    $before = CanonicalEntries::listOf([
        ['providerMediaId' => '1', 'score' => 8.0, 'notes' => '', 'watchedEpisodeNumbers' => [1, 2, 3]],
        ['providerMediaId' => '2'],
    ]);
    $after = CanonicalEntries::listOf([
        ['providerMediaId' => '2'],
        ['providerMediaId' => '1', 'score' => 7.999, 'notes' => null, 'watchedEpisodeNumbers' => [3, 1, 2]],
    ]);

    expect((new ListComparator)->compare($before, $after)->isEmpty())->toBeTrue();
});

test('does not report a change to a title, a total episode count, the details of the anime or the time a note was edited', function () {
    $before = CanonicalEntries::listOf([[]]);
    $after = CanonicalEntries::listOf([[
        'title' => 'Cowboy Bebop (Remastered)',
        'episodesTotal' => 26,
        'type' => 'movie',
        'airingStatus' => 'airing',
        'myanimelistId' => '2',
        'noteUpdatedAt' => '2027-01-01T00:00:00.000000Z',
    ]]);

    expect((new ListComparator)->compare($before, $after)->isEmpty())->toBeTrue();
});

test('lists changed fields by name', function () {
    $changes = (new ListComparator)->compare(
        CanonicalEntries::listOf([['status' => 'watching', 'notes' => 'a']]),
        CanonicalEntries::listOf([['status' => 'completed', 'notes' => 'b']]),
    );

    expect(array_map(fn (FieldChange $change) => $change->field, $changes->updated[0]->fields))->toBe(['notes', 'status']);
});

test('refuses to compare lists hashed under different format versions', function () {
    $current = CanonicalEntries::listOf([[]]);
    $older = new CanonicalList([], [], $current->contentHash, 0);

    expect(fn () => (new ListComparator)->compare($older, $current))->toThrow(LogicException::class, 'format versions 0 and 3');
});
