<?php

use App\Models\Connection;
use App\Models\ListVersion;
use App\Models\Snapshot;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\Archives;
use Tests\Support\CanonicalEntries;

beforeEach(function () {
    Storage::fake('backups');
    $this->actingAs(User::factory()->create());
});

/**
 * Store three versions, so that the first is no longer a working version in SQLite.
 *
 * Version 1 has Cowboy Bebop (watching) and Trigun. Version 2 completes Cowboy Bebop with another episode, drops
 * Trigun and adds Monster. Version 3 drops Monster and adds Berserk.
 */
function connectionWithThreeSnapshots(array $attributes = []): Connection
{
    $connection = Connection::factory()->create($attributes);
    $bebop = fn (string $status, array $numbers): array => [
        'providerMediaId' => '1', 'title' => 'Cowboy Bebop', 'status' => $status, 'episodesWatched' => 3, 'episodesTotal' => 13,
        'watchedEpisodeNumbers' => $numbers, 'reminder' => null,
    ];

    Archives::store($connection, CanonicalEntries::animeListOf([
        $bebop('watching', [13, 15, 16]),
        ['providerMediaId' => '2', 'title' => 'Trigun'],
    ]), '2026-11-26 03:00:00');
    Archives::store($connection, CanonicalEntries::animeListOf([
        $bebop('completed', [13, 15, 17]),
        ['providerMediaId' => '3', 'title' => 'Monster'],
    ]), '2026-11-27 03:00:00');
    Archives::store($connection, CanonicalEntries::animeListOf([
        $bebop('completed', [13, 15, 17]),
        ['providerMediaId' => '4', 'title' => 'Berserk'],
    ]), '2026-11-28 03:00:00');

    return $connection->refresh();
}

test('compares any two retained snapshots from their files, including one no longer kept in SQLite', function () {
    connectionWithThreeSnapshots();

    expect(ListVersion::query()->pluck('version_number')->sort()->values()->all())->toBe([2, 3]);

    Livewire::test('pages::snapshots.compare', ['from' => '1', 'to' => '3'])
        ->assertSee('Version 1 to version 3')
        ->assertSee('Read from the snapshot files.')
        ->assertSeeInOrder(['Added', '(1)', 'Berserk'])
        ->assertSeeInOrder(['Removed', '(1)', 'Trigun'])
        ->assertSeeInOrder(['Modified', '(1)', 'Cowboy Bebop'])
        ->assertSeeInOrder(['Status', 'watching', 'completed'])
        ->assertSeeInOrder(['[13, 15, 16]', '3 of 13 watched', '[13, 15, 17]', '3 of 13 watched'])
        ->assertDontSee('Monster');
});

test('labels the direction, and says so when comparing backwards', function () {
    connectionWithThreeSnapshots();

    Livewire::test('pages::snapshots.compare', ['from' => '1', 'to' => '3'])
        ->assertSee('Added means only in version 3. Removed means only in version 1.')
        ->assertDontSeeHtml('data-test="backwards-note"');

    Livewire::test('pages::snapshots.compare', ['from' => '3', 'to' => '1'])
        ->assertSee('Version 3 to version 1')
        ->assertSee('Added means only in version 1. Removed means only in version 3.')
        ->assertSeeHtml('data-test="backwards-note"')
        ->assertSeeInOrder(['Added', '(1)', 'Trigun'])
        ->assertSeeInOrder(['Removed', '(1)', 'Berserk'])
        ->assertSeeInOrder(['Status', 'completed', 'watching']);
});

test('judges changes by the same rules as the comparison of the working versions', function () {
    connectionWithThreeSnapshots();

    $fromDatabase = Livewire::test('pages::snapshots.compare')->instance()->comparison;
    $fromArchives = Livewire::test('pages::snapshots.compare', ['from' => '2', 'to' => '3'])->instance()->comparison;

    expect($fromDatabase['source'])->toBe('database')
        ->and($fromArchives['source'])->toBe('archive')
        ->and([$fromArchives['from'], $fromArchives['to']])->toBe([$fromDatabase['from'], $fromDatabase['to']])
        ->and($fromArchives['changes'])->toEqual($fromDatabase['changes']);
});

test('lists every retained snapshot to choose from, newest first, with its date and entries', function () {
    connectionWithThreeSnapshots();

    Livewire::test('pages::snapshots.compare')
        ->assertSeeHtml('data-test="selection"')
        ->assertSeeInOrder(['Version 3 · Nov 28, 2026 03:00 · 2 entries', 'Version 2 · Nov 27, 2026 03:00 · 2 entries', 'Version 1 · Nov 26, 2026 03:00 · 2 entries']);
});

test('offers a choice only once there are two snapshots to choose between', function () {
    $connection = Connection::factory()->create();
    Archives::store($connection, CanonicalEntries::populatedList());

    Livewire::test('pages::snapshots.compare')->assertDontSeeHtml('data-test="selection"');
});

test('says what is missing from a choice that cannot be compared', function (string $from, string $to, string $message) {
    connectionWithThreeSnapshots();

    Livewire::test('pages::snapshots.compare', ['from' => $from, 'to' => $to])
        ->assertSee($message)
        ->assertDontSeeHtml('data-test="changes"');
})->with([
    'only the first chosen' => ['1', '', 'Choose both snapshots to compare'],
    'only the second chosen' => ['', '2', 'Choose both snapshots to compare'],
    'the same snapshot twice' => ['2', '2', 'Choose two different snapshots to compare.'],
    'a snapshot that does not exist' => ['1', '99', 'One of the chosen snapshots is not kept for this account.'],
    'a version that is not a number' => ['abc', '2', 'One of the chosen snapshots is not kept for this account.'],
]);

test('never reaches the snapshots of another account', function () {
    $first = connectionWithThreeSnapshots(['username' => 'aaa']);
    $other = Connection::factory()->create(['username' => 'zzz']);
    Archives::store($other, CanonicalEntries::animeListOf([['providerMediaId' => '9', 'title' => 'Other Account Show']]), '2026-11-26 03:00:00');
    Snapshot::query()->where('connection_id', $first->id)->where('version_number', 3)->delete();

    Livewire::test('pages::snapshots.compare', ['connection' => $first->uuid, 'from' => '1', 'to' => '3'])
        ->assertSee('One of the chosen snapshots is not kept for this account.')
        ->assertDontSee('Other Account Show');
});

test('reports a snapshot file that is missing or altered, and keeps the page working', function () {
    connectionWithThreeSnapshots();

    Storage::disk('backups')->delete(Snapshot::query()->where('version_number', 1)->sole()->path);

    Livewire::test('pages::snapshots.compare', ['from' => '1', 'to' => '3'])
        ->assertSeeHtml('data-test="comparison-error"')
        ->assertSee('These snapshots could not be compared.')
        ->assertSee('The snapshot file is missing from the archive.')
        ->assertSeeHtml('data-test="selection"');

    Storage::disk('backups')->put(Snapshot::query()->where('version_number', 3)->sole()->path, 'tampered');

    Livewire::test('pages::snapshots.compare', ['from' => '2', 'to' => '3'])
        ->assertSee('does not match its recorded checksum');
});

test('going back to the latest two versions clears the choice', function () {
    connectionWithThreeSnapshots();

    Livewire::test('pages::snapshots.compare', ['from' => '1', 'to' => '3'])
        ->assertSeeHtml('data-test="latest-versions"')
        ->call('useLatestVersions')
        ->assertSet('from', '')
        ->assertSet('to', '')
        ->assertSee('Version 2 to version 3')
        ->assertSee('Read from the working versions in the database.')
        ->assertDontSeeHtml('data-test="latest-versions"');
});

test('choosing another account starts again from its latest two versions', function () {
    $first = connectionWithThreeSnapshots(['username' => 'aaa']);
    $second = connectionWithThreeSnapshots(['username' => 'zzz']);

    Livewire::test('pages::snapshots.compare', ['connection' => $first->uuid, 'from' => '1', 'to' => '3'])
        ->set('connection', $second->uuid)
        ->assertSet('from', '')
        ->assertSet('to', '')
        ->assertSee('Version 2 to version 3');
});

test('compares snapshots of a disconnected account without contacting the provider', function () {
    Http::preventStrayRequests();
    connectionWithThreeSnapshots(['status' => 'disconnected']);

    Livewire::test('pages::snapshots.compare', ['from' => '1', 'to' => '2'])
        ->assertSee('Version 1 to version 2')
        ->assertSee('Monster');
    Http::assertNothingSent();
});
