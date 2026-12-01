<?php

use App\Backup\ListComparator;
use Tests\Support\AnicaFixtures;
use Tests\Support\CanonicalEntries;

test('does not report a change when Anica only changes catalog data or the time a note was edited', function (string $path, mixed $value) {
    $before = CanonicalEntries::fromAnica([AnicaFixtures::entryFor(1)]);
    $after = CanonicalEntries::fromAnica([AnicaFixtures::entryFor(1, [$path => $value])]);

    expect((new ListComparator)->compare($before, $after)->isEmpty())->toBeTrue();
})->with([
    'the anime status' => ['anime.status', 'airing'],
    'the anime type' => ['anime.type', 'movie'],
    'the reported episode count' => ['anime.reported_ep_count', 30],
    'the episode count' => ['anime.episode_count', 26],
    'the romanized title' => ['anime.title.ro', 'Cowboy Bebop (renamed)'],
    'the time the note was edited' => ['note.updated_at', '2027-01-01T00:00:00.000000Z'],
]);

test('reports a note edit or a reminder edit at Anica as a change of that field', function (string $path, mixed $value, string $field) {
    $changes = (new ListComparator)->compare(
        CanonicalEntries::fromAnica([AnicaFixtures::entryFor(1)]),
        CanonicalEntries::fromAnica([AnicaFixtures::entryFor(1, [$path => $value])]),
    );

    expect($changes->summary())->toBe(['added' => 0, 'removed' => 0, 'updated' => 1])
        ->and(array_keys(CanonicalEntries::changedFields($changes)))->toBe([$field]);
})->with([
    'a note edit' => ['note.body', 'A new note', 'notes'],
    'a reminder edit' => ['reminder.when_finished', true, 'reminder'],
]);

test('reports a different watched episode at Anica even when the count is the same', function (array $before, array $after) {
    $changes = (new ListComparator)->compare(
        CanonicalEntries::fromAnica([AnicaFixtures::entryFor(1, ['watched_episodes' => count($before), 'watched_episode_numbers' => $before])]),
        CanonicalEntries::fromAnica([AnicaFixtures::entryFor(1, ['watched_episodes' => count($after), 'watched_episode_numbers' => $after])]),
    );

    expect(CanonicalEntries::changedFields($changes))->toBe([
        'watched_episode_numbers' => ['before' => $before, 'after' => $after],
    ]);
})->with([
    'episodes from the start' => [[1, 2], [1, 3]],
    'episodes of a later season' => [[13, 15, 16], [13, 15, 17]],
]);

test('does not report Anica sending the same watched episodes in another order', function () {
    $changes = (new ListComparator)->compare(
        CanonicalEntries::fromAnica([AnicaFixtures::entryFor(1, ['watched_episodes' => 3, 'watched_episode_numbers' => [13, 15, 16]])]),
        CanonicalEntries::fromAnica([AnicaFixtures::entryFor(1, ['watched_episodes' => 3, 'watched_episode_numbers' => [16, 13, 15]])]),
    );

    expect($changes->isEmpty())->toBeTrue();
});

test('keeps the whole entry from each list beside what changed, so the count can be shown with the episode numbers', function () {
    $changes = (new ListComparator)->compare(
        CanonicalEntries::listOf([['episodesWatched' => 3, 'episodesTotal' => 13, 'watchedEpisodeNumbers' => [13, 15, 16]]]),
        CanonicalEntries::listOf([['episodesWatched' => 3, 'episodesTotal' => 13, 'watchedEpisodeNumbers' => [13, 15, 17]]]),
    );

    $change = $changes->updated[0];

    expect(array_map(fn ($field) => $field->field, $change->fields))->toBe(['watched_episode_numbers'])
        ->and($change->before->fields['episodes_watched'])->toBe(3)
        ->and($change->after->fields['episodes_watched'])->toBe(3)
        ->and($change->before->fields['watched_episode_numbers'])->toBe([13, 15, 16])
        ->and($change->after->fields['watched_episode_numbers'])->toBe([13, 15, 17]);
});
