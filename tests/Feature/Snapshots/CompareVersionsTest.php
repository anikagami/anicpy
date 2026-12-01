<?php

use App\Backup\ListChanges;
use App\Models\Connection;
use App\Models\ListVersion;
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
 * Store two versions: the second changes one entry, drops one and adds one.
 */
function connectionWithTwoVersions(array $attributes = []): Connection
{
    $connection = Connection::factory()->create($attributes);

    Archives::store($connection, CanonicalEntries::animeListOf([
        ['providerMediaId' => '1', 'title' => 'Cowboy Bebop', 'status' => 'watching', 'episodesWatched' => 3, 'episodesTotal' => 13, 'watchedEpisodeNumbers' => [13, 15, 16], 'reminder' => null],
        ['providerMediaId' => '2', 'title' => 'Trigun'],
    ]), '2026-11-26 03:00:00');

    Archives::store($connection, CanonicalEntries::animeListOf([
        ['providerMediaId' => '1', 'title' => 'Cowboy Bebop', 'status' => 'completed', 'episodesWatched' => 3, 'episodesTotal' => 13, 'watchedEpisodeNumbers' => [13, 15, 17], 'reminder' => null],
        ['providerMediaId' => '3', 'title' => 'Monster'],
    ]), '2026-11-27 03:00:00');

    return $connection->refresh();
}

test('shows the added, removed and modified titles between the previous and the current version', function () {
    connectionWithTwoVersions();

    Livewire::test('pages::snapshots.compare')
        ->assertSeeHtml('data-test="added"')
        ->assertSeeInOrder(['Added', '(1)', 'Monster'])
        ->assertSeeInOrder(['Removed', '(1)', 'Trigun'])
        ->assertSeeInOrder(['Modified', '(1)', 'Cowboy Bebop']);
});

test('shows the before and after value of each modified field', function () {
    connectionWithTwoVersions();

    Livewire::test('pages::snapshots.compare')
        ->assertSeeHtml('data-test="field-status"')
        ->assertSeeInOrder(['Status', 'watching', 'completed']);
});

test('shows watched episode numbers as lists beside the unchanged count', function () {
    connectionWithTwoVersions();

    Livewire::test('pages::snapshots.compare')
        ->assertSeeHtml('data-test="field-watched_episode_numbers"')
        ->assertSeeInOrder(['Watched episode numbers', '[13, 15, 16]', '3 of 13 watched', '[13, 15, 17]', '3 of 13 watched'])
        ->assertDontSeeHtml('data-test="field-episodes_watched"');
});

test('shows the count change too when the count changed with the episode numbers', function () {
    $connection = Connection::factory()->create();
    Archives::store($connection, CanonicalEntries::animeListOf([
        ['providerMediaId' => '1', 'episodesWatched' => 2, 'episodesTotal' => 13, 'watchedEpisodeNumbers' => [1, 2], 'reminder' => null],
    ]), '2026-11-26 03:00:00');
    Archives::store($connection, CanonicalEntries::animeListOf([
        ['providerMediaId' => '1', 'episodesWatched' => 3, 'episodesTotal' => 13, 'watchedEpisodeNumbers' => [1, 2, 3], 'reminder' => null],
    ]), '2026-11-27 03:00:00');

    Livewire::test('pages::snapshots.compare')
        ->assertSeeHtml('data-test="field-episodes_watched"')
        ->assertSeeInOrder(['Episodes watched', '2', '3'])
        ->assertSeeInOrder(['[1, 2]', '2 of 13 watched', '[1, 2, 3]', '3 of 13 watched']);
});

test('labels the direction of the comparison', function () {
    connectionWithTwoVersions();

    Livewire::test('pages::snapshots.compare')
        ->assertSee('Version 1 to version 2')
        ->assertSee('Added means only in version 2. Removed means only in version 1.')
        ->assertSee('Nov 26, 2026 03:00')
        ->assertSee('Nov 27, 2026 03:00');
});

test('reads SQLite alone, with the archive files gone and the provider unreachable', function () {
    Http::preventStrayRequests();
    connectionWithTwoVersions();
    Storage::disk('backups')->deleteDirectory('anica');

    Livewire::test('pages::snapshots.compare')
        ->assertSee('Monster')
        ->assertSee('Trigun');
    Http::assertNothingSent();
});

test('compares the two working versions once older ones have been rotated out', function () {
    $connection = connectionWithTwoVersions();
    Archives::store($connection, CanonicalEntries::animeListOf([
        ['providerMediaId' => '3', 'title' => 'Monster'],
        ['providerMediaId' => '4', 'title' => 'Berserk'],
    ]), '2026-11-28 03:00:00');

    expect(ListVersion::query()->pluck('version_number')->sort()->values()->all())->toBe([2, 3]);

    Livewire::test('pages::snapshots.compare')
        ->assertSee('Version 2 to version 3')
        ->assertSeeInOrder(['Added', '(1)', 'Berserk'])
        ->assertSeeInOrder(['Removed', '(1)', 'Cowboy Bebop'])
        ->assertDontSee('Trigun');
});

test('says there is nothing to compare for an account without a backup or with a single version', function () {
    Livewire::test('pages::snapshots.compare')->assertSee('No accounts are connected yet');

    $connection = Connection::factory()->create();
    Livewire::test('pages::snapshots.compare')->assertSee('This account has not been backed up yet.');

    Archives::store($connection, CanonicalEntries::populatedList());
    Livewire::test('pages::snapshots.compare')
        ->assertSeeHtml('data-test="single-version"')
        ->assertDontSeeHtml('data-test="changes"');
});

test('compares the account chosen and never mixes accounts up', function () {
    connectionWithTwoVersions(['username' => 'aaa']);
    $other = Connection::factory()->create(['username' => 'zzz']);
    Archives::store($other, CanonicalEntries::animeListOf([['providerMediaId' => '9', 'title' => 'Other Account Show']]), '2026-11-26 03:00:00');
    Archives::store($other, CanonicalEntries::animeListOf([['providerMediaId' => '9', 'title' => 'Other Account Show', 'status' => 'dropped']]), '2026-11-27 03:00:00');

    Livewire::test('pages::snapshots.compare')
        ->assertSee('Monster')
        ->assertDontSee('Other Account Show')
        ->set('connection', $other->uuid)
        ->assertSee('Other Account Show')
        ->assertDontSee('Monster');

    Livewire::test('pages::snapshots.compare', ['connection' => 'no-such-connection'])->assertSee('Monster');
});

test('links to the comparison from the snapshots page only when there is something to compare', function () {
    $single = Connection::factory()->create(['username' => 'aaa']);
    Archives::store($single, CanonicalEntries::populatedList());

    Livewire::test('pages::snapshots.index')->assertDontSeeHtml('data-test="compare-latest"');

    $double = connectionWithTwoVersions(['username' => 'zzz']);

    Livewire::test('pages::snapshots.index', ['connection' => $double->uuid])
        ->assertSeeHtml('data-test="compare-latest"')
        ->assertSeeHtml('href="'.e(route('snapshots.compare', ['connection' => $double->uuid, 'list' => 'anime'])).'"');
});

test('stops listing at the limit and says how many are not shown', function () {
    $entries = array_map(fn (int $id) => CanonicalEntries::watching(['providerMediaId' => (string) $id, 'title' => "Show {$id}"]), range(1, 5));

    $this->blade('<x-list-changes :changes="$changes" :limit="2" />', ['changes' => new ListChanges(added: $entries)])
        ->assertSee('Show 2')
        ->assertDontSee('Show 3')
        ->assertSee('and 3 more that are not shown');
});

test('says the lists are the same when nothing differs', function () {
    $this->blade('<x-list-changes :changes="$changes" />', ['changes' => new ListChanges])
        ->assertSeeHtml('data-test="no-differences"')
        ->assertDontSeeHtml('data-test="added"');
});
