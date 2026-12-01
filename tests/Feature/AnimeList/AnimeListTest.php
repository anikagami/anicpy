<?php

use App\Backup\DisplaySettings;
use App\Enums\ListView;
use App\Integrations\Data\MediaList;
use App\Integrations\Data\ProviderCapabilities;
use App\Integrations\Enums\ListField;
use App\Integrations\ProviderRegistry;
use App\Models\Connection;
use App\Models\ListEntry;
use App\Models\ListVersion;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\Support\CanonicalEntries;
use Tests\Support\FakeAnimeProvider;
use Tests\Support\FakePersonalAccessTokenAuthentication;
use Tests\Support\StoredVersions;

beforeEach(function () {
    $this->actingAs(User::factory()->create());
});

/**
 * Store a list as the current version of a new connection.
 *
 * @param  array<string, mixed>  $attributes
 * @param  list<array<string, mixed>>  $entries  The MediaEntry arguments of each entry, by name.
 */
function browsableConnection(array $entries, array $attributes = [], int $version = 1): Connection
{
    $connection = Connection::factory()->create($attributes);
    $list = new MediaList(array_map(CanonicalEntries::animeEntry(...), $entries));
    $stored = StoredVersions::store($connection, $list, $version);
    $connection->ensureList()->update(['current_version_id' => $stored->id]);

    return $connection;
}

test('guests cannot browse the list', function () {
    auth()->logout();

    $this->get(route('anime-list.index'))->assertRedirect(route('login'));
});

test('invites the administrator to connect an account when there is none', function () {
    Livewire::test('pages::media-list.index')
        ->assertSee('No accounts are connected yet')
        ->assertSeeHtml('href="'.route('connections.index').'"');
});

test('says an account has no list to browse before its first backup', function () {
    Connection::factory()->create();

    Livewire::test('pages::media-list.index')
        ->assertSee('This account\'s anime list has not been backed up yet.')
        ->assertDontSeeHtml('data-test="entries"');
});

test('lists the entries of the current version only', function () {
    $connection = browsableConnection([
        ['providerMediaId' => '1', 'title' => 'Cowboy Bebop'],
        ['providerMediaId' => '2', 'title' => 'Trigun'],
    ], version: 3);
    $previous = StoredVersions::store($connection, new MediaList([CanonicalEntries::animeEntry(['providerMediaId' => '9', 'title' => 'Old Version Only'])]), 2);
    $connection->ensureList()->update(['previous_version_id' => $previous->id]);
    browsableConnection([['providerMediaId' => '1', 'title' => 'Another Account Entry']]);

    Livewire::test('pages::media-list.index', ['connection' => $connection->uuid])
        ->assertSee('Cowboy Bebop')
        ->assertSee('Trigun')
        ->assertDontSee('Old Version Only')
        ->assertDontSee('Another Account Entry')
        ->assertSee('Version 3');
});

test('browses the first account unless another is chosen, ignoring an unknown choice', function () {
    $first = browsableConnection([['providerMediaId' => '1', 'title' => 'First Account Show']], ['username' => 'aaa']);
    $second = browsableConnection([['providerMediaId' => '1', 'title' => 'Second Account Show']], ['username' => 'zzz']);

    Livewire::test('pages::media-list.index')
        ->assertSet('connection', $first->uuid)
        ->assertSee('First Account Show')
        ->assertDontSee('Second Account Show')
        ->set('connection', $second->uuid)
        ->assertSee('Second Account Show')
        ->assertDontSee('First Account Show');

    Livewire::test('pages::media-list.index', ['connection' => 'no-such-connection'])
        ->assertSet('connection', $first->uuid)
        ->assertSee('First Account Show');
});

test('searches titles and notes without regard to case', function () {
    browsableConnection([
        ['providerMediaId' => '1', 'title' => 'Cowboy Bebop', 'notes' => null],
        ['providerMediaId' => '2', 'title' => 'Trigun', 'notes' => 'Rewatch with friends'],
        ['providerMediaId' => '3', 'title' => 'Monster', 'notes' => null],
    ]);

    Livewire::test('pages::media-list.index')
        ->set('search', 'BEBOP')
        ->assertSee('Cowboy Bebop')->assertDontSee('Trigun')->assertDontSee('Monster')
        ->set('search', 'friends')
        ->assertSee('Trigun')->assertDontSee('Cowboy Bebop')
        ->set('search', 'nothing like this')
        ->assertSee('No entries match the search.');
});

test('searches for a percent sign or underscore literally', function () {
    browsableConnection([
        ['providerMediaId' => '1', 'title' => '100% Pure', 'notes' => null],
        ['providerMediaId' => '2', 'title' => 'Plain Title', 'notes' => null],
        ['providerMediaId' => '3', 'title' => 'Snake_Case', 'notes' => null],
    ]);

    Livewire::test('pages::media-list.index')
        ->set('search', '%')->assertSee('100% Pure')->assertDontSee('Plain Title')
        ->set('search', '_')->assertSee('Snake_Case')->assertDontSee('Plain Title');
});

test('filters by status and counts each status', function () {
    browsableConnection([
        ['providerMediaId' => '1', 'title' => 'Cowboy Bebop', 'status' => 'watching'],
        ['providerMediaId' => '2', 'title' => 'Trigun', 'status' => 'completed'],
        ['providerMediaId' => '3', 'title' => 'Monster', 'status' => 'completed'],
    ]);

    $page = Livewire::test('pages::media-list.index')
        ->assertSee('Completed (2)')
        ->assertSee('Watching (1)')
        ->set('status', 'completed');

    $page->assertSee('Trigun')->assertSee('Monster')->assertDontSee('Cowboy Bebop');
    expect($page->instance()->statusCounts)->toBe(['completed' => 2, 'watching' => 1]);
});

test('shows progress as the stored watched count over the stored total, never from the episode numbers', function () {
    browsableConnection([[
        'providerMediaId' => '1',
        'title' => 'Cowboy Bebop',
        'episodesWatched' => 3,
        'episodesTotal' => 13,
        'watchedEpisodeNumbers' => [13, 15, 16, 20, 21], 'reminder' => null,
    ], [
        'providerMediaId' => '2',
        'title' => 'Unknown Length',
        'episodesWatched' => 5,
        'episodesTotal' => null,
        'watchedEpisodeNumbers' => [1, 2], 'reminder' => null,
    ]]);

    Livewire::test('pages::media-list.index')
        ->assertSee('3 / 13')
        ->assertSee('5 / ?')
        ->assertDontSee('5 / 13');
});

test('sorts by title without regard to case, by progress and by status, and ignores an unknown column', function () {
    browsableConnection([
        ['providerMediaId' => '1', 'title' => 'beta', 'episodesWatched' => 9, 'status' => 'watching'],
        ['providerMediaId' => '2', 'title' => 'Alpha', 'episodesWatched' => 1, 'status' => 'completed'],
        ['providerMediaId' => '3', 'title' => 'Gamma', 'episodesWatched' => 5, 'status' => 'dropped'],
    ]);
    $titles = fn ($page) => $page->instance()->entries->pluck('title')->all();

    $page = Livewire::test('pages::media-list.index');
    expect($titles($page))->toBe(['Alpha', 'beta', 'Gamma']);

    $page->call('sort', 'title');
    expect($titles($page))->toBe(['Gamma', 'beta', 'Alpha']);

    $page->call('sort', 'progress');
    expect($titles($page))->toBe(['Alpha', 'Gamma', 'beta']);

    $page->call('sort', 'progress');
    expect($titles($page))->toBe(['beta', 'Gamma', 'Alpha']);

    $page->call('sort', 'status');
    expect($titles($page))->toBe(['Alpha', 'Gamma', 'beta']);

    $page->call('sort', 'password');
    expect($page->get('sortBy'))->toBe('status');
});

test('lists twenty-five entries a page', function () {
    browsableConnection(array_map(
        fn (int $number): array => ['providerMediaId' => (string) $number, 'title' => sprintf('Show %02d', $number)],
        range(1, 30),
    ));

    $page = Livewire::test('pages::media-list.index')
        ->assertSee('Show 25')
        ->assertDontSee('Show 26');

    expect($page->instance()->entries->total())->toBe(30);

    $page->call('gotoPage', 2)->assertSee('Show 26')->assertDontSee('Show 01');
});

test('lists twenty-five entries a page with the pagination controls by default', function () {
    browsableConnection(array_map(
        fn (int $number): array => ['providerMediaId' => (string) $number, 'title' => sprintf('Show %02d', $number)],
        range(1, 30),
    ));

    Livewire::test('pages::media-list.index')
        ->assertSee('Showing 1 to 25 of 30 results')
        ->assertSeeHtml('nextPage');
});

test('lists every entry on one page, without pagination controls, when the administrator chose the full list', function () {
    app(DisplaySettings::class)->saveListView(ListView::Full);
    browsableConnection(array_map(
        fn (int $number): array => ['providerMediaId' => (string) $number, 'title' => sprintf('Show %02d', $number)],
        range(1, 30),
    ));

    $page = Livewire::test('pages::media-list.index')
        ->assertSee('Show 01')
        ->assertSee('Show 26')
        ->assertSee('Show 30')
        ->assertDontSee('Showing 1 to')
        ->assertDontSeeHtml('nextPage');

    expect($page->instance()->entries)->toHaveCount(30);
});

test('searching, filtering and sorting still apply to the full list', function () {
    app(DisplaySettings::class)->saveListView(ListView::Full);
    browsableConnection([
        ['providerMediaId' => '1', 'title' => 'Alpha', 'status' => 'watching', 'episodesWatched' => 3],
        ['providerMediaId' => '2', 'title' => 'beta', 'status' => 'completed', 'episodesWatched' => 12],
        ['providerMediaId' => '3', 'title' => 'Gamma', 'status' => 'watching', 'episodesWatched' => 1],
    ]);
    $titles = fn ($page): array => $page->instance()->entries->pluck('title')->all();

    $page = Livewire::test('pages::media-list.index');
    expect($titles($page))->toBe(['Alpha', 'beta', 'Gamma']);

    $page->call('sort', 'progress');
    expect($titles($page))->toBe(['Gamma', 'Alpha', 'beta']);

    $page->set('status', 'watching');
    expect($titles($page))->toBe(['Gamma', 'Alpha']);

    $page->set('search', 'gam');
    expect($titles($page))->toBe(['Gamma']);
});

test('an account that has not been backed up shows no list whichever way the list is shown', function (ListView $view) {
    app(DisplaySettings::class)->saveListView($view);
    Connection::factory()->create();

    Livewire::test('pages::media-list.index')->assertSeeHtml('data-test="no-backup"');
})->with([
    'in pages' => [ListView::Paginated],
    'the full list' => [ListView::Full],
]);

test('returns to the first page when the search changes', function () {
    browsableConnection(array_map(
        fn (int $number): array => ['providerMediaId' => (string) $number, 'title' => sprintf('Show %02d', $number)],
        range(1, 30),
    ));

    Livewire::test('pages::media-list.index')
        ->call('gotoPage', 2)
        ->set('search', 'Show')
        ->assertSee('Show 01');
});

test('browses while the account is disconnected or must authorize again, without contacting the provider', function (string $state) {
    Http::preventStrayRequests();
    $connection = browsableConnection([['providerMediaId' => '1', 'title' => 'Cowboy Bebop']]);
    $connection->update(['status' => $state]);

    Livewire::test('pages::media-list.index')
        ->assertSee('Cowboy Bebop')
        ->assertSeeHtml('data-test="offline-note"');

    $this->get(route('anime-list.index'))->assertOk()->assertSee('Cowboy Bebop');
    Http::assertNothingSent();
})->with([
    'disconnected' => 'disconnected',
    'reauthorization required' => 'reauthorization_required',
]);

test('a connected account shows no offline note', function () {
    browsableConnection([['providerMediaId' => '1', 'title' => 'Cowboy Bebop']]);

    Livewire::test('pages::media-list.index')->assertDontSeeHtml('data-test="offline-note"');
});

test('shows only the personal fields the provider supplies', function () {
    app(ProviderRegistry::class)->register(
        'minimal',
        fn () => new FakeAnimeProvider('minimal', new ProviderCapabilities(listFields: [ListField::Status])),
        FakePersonalAccessTokenAuthentication::class,
    );
    app(ProviderRegistry::class)->register(
        'rich',
        fn () => new FakeAnimeProvider('rich', new ProviderCapabilities(listFields: [ListField::Status, ListField::Score, ListField::EpisodesWatched, ListField::EpisodesTotal])),
        FakePersonalAccessTokenAuthentication::class,
    );
    $entry = ['providerMediaId' => '1', 'title' => 'Cowboy Bebop', 'score' => 8.5, 'episodesWatched' => 3, 'episodesTotal' => 13];
    $minimal = browsableConnection([$entry], ['provider' => 'minimal', 'username' => 'aaa']);
    $rich = browsableConnection([$entry], ['provider' => 'rich', 'username' => 'bbb']);

    Livewire::test('pages::media-list.index', ['connection' => $minimal->uuid])
        ->assertSee('Status')
        ->assertDontSee('Progress')
        ->assertDontSee('Score')
        ->assertDontSee('3 / 13')
        ->assertDontSee('8.50');

    Livewire::test('pages::media-list.index', ['connection' => $rich->uuid])
        ->assertSee('Progress')
        ->assertSee('Score')
        ->assertSee('3 / 13')
        ->assertSee('8.50');
});

test('shows the title and every stored field for a provider that is no longer registered', function () {
    $connection = browsableConnection([['providerMediaId' => '1', 'title' => 'Cowboy Bebop', 'score' => 8.5, 'episodesWatched' => 3, 'episodesTotal' => 13]], ['provider' => 'retired']);
    $entry = ListEntry::query()->where('provider_media_id', '1')->sole();

    Livewire::test('pages::media-list.index')
        ->assertSee('Cowboy Bebop')
        ->assertSee('retired · ')
        ->assertDontSee('3 / 13')
        ->call('show', $entry->id)
        ->assertSee('Episodes watched')
        ->assertSee('8.50')
        ->assertSee('13');
});

test('names the selected account with its provider\'s logo', function () {
    browsableConnection([['providerMediaId' => '1', 'title' => 'Cowboy Bebop']], ['username' => 'akira', 'display_name' => 'Main account']);

    Livewire::test('pages::media-list.index')
        ->assertSeeHtml('src="'.asset('anica.png').'"')
        ->assertSeeHtml('alt="Anica"')
        ->assertSee('Main account')
        ->assertDontSee('Anica · ');
});

test('the detail view shows the watched count and the individual episode numbers apart', function () {
    $connection = browsableConnection([[
        'providerMediaId' => '1',
        'title' => 'Cowboy Bebop',
        'status' => 'watching',
        'episodesWatched' => 3,
        'episodesTotal' => 13,
        'startedAt' => CarbonImmutable::parse('2026-11-01', 'UTC'),
        'notes' => 'Rewatching with friends',
        'watchedEpisodeNumbers' => [13, 15, 16], 'reminder' => null,
    ]]);
    $entry = ListEntry::query()->where('provider_media_id', '1')->sole();

    Livewire::test('pages::media-list.index', ['connection' => $connection->uuid])
        ->assertDontSeeHtml('data-test="entry-details"')
        ->call('show', $entry->id)
        ->assertDispatched('modal-show')
        ->assertSeeHtml('data-test="entry-details"')
        ->assertSee('3 of 13 episodes')
        ->assertSee('[13, 15, 16]')
        ->assertSee('Nov 1, 2026')
        ->assertSee('Rewatching with friends');
});

test('the detail view shows the reminder and the details of the anime, and leaves out what an entry does not have', function () {
    $connection = browsableConnection([
        [
            'providerMediaId' => '1',
            'title' => 'Cowboy Bebop',
            'reminder' => ['remind_at' => '2026-12-01T09:00:00.000000Z', 'when_finished' => false],
            'titleEnglish' => 'Cowboy Bebop (English)',
            'type' => 'tv',
            'anilistId' => '1',
        ],
        [
            'providerMediaId' => '2',
            'title' => 'Trigun',
            'watchedEpisodeNumbers' => [],
            'reminder' => null,
            'titleEnglish' => null,
            'titleJapanese' => null,
            'type' => null,
            'airingStatus' => null,
            'isNsfw' => null,
            'anilistId' => null,
            'myanimelistId' => null,
            'reportedEpisodeCount' => null,
            'noteUpdatedAt' => null,
        ],
    ]);
    $bebop = ListEntry::query()->where('provider_media_id', '1')->sole();
    $trigun = ListEntry::query()->where('provider_media_id', '2')->sole();

    Livewire::test('pages::media-list.index', ['connection' => $connection->uuid])
        ->call('show', $bebop->id)
        ->assertSee('Reminder')
        ->assertSee('remind_at: 2026-12-01T09:00:00.000000Z; when_finished: No')
        ->assertSee('More details')
        ->assertSee('Cowboy Bebop (English)')
        ->assertSee('AniList ID')
        ->call('show', $trigun->id)
        ->assertDontSee('Reminder')
        ->assertDontSee('Watched episode numbers')
        ->assertDontSee('More details');
});

test('the detail view cannot open an entry outside the list being browsed', function () {
    browsableConnection([['providerMediaId' => '1', 'title' => 'Browsed Show']]);
    $foreign = browsableConnection([['providerMediaId' => '1', 'title' => 'Foreign Secret']], ['username' => 'zzz']);
    $foreignEntry = ListEntry::query()->where('list_version_id', $foreign->ensureList()->current_version_id)->sole();
    $stale = ListVersion::factory()->for($foreign)->create(['version_number' => 2]);
    $staleEntry = ListEntry::factory()->for($stale, 'version')->create(['title' => 'Rotated Out']);

    Livewire::test('pages::media-list.index')
        ->call('show', $foreignEntry->id)
        ->call('show', $staleEntry->id)
        ->assertDontSee('Foreign Secret')
        ->assertDontSee('Rotated Out')
        ->assertDontSeeHtml('data-test="entry-details"');
});

test('the open entry cannot be changed from the browser', function () {
    $connection = browsableConnection([['providerMediaId' => '1', 'title' => 'Cowboy Bebop']]);
    $entry = ListEntry::query()->where('list_version_id', $connection->ensureList()->current_version_id)->sole();

    $page = Livewire::test('pages::media-list.index')->call('show', $entry->id);

    expect(fn () => $page->set('viewing', $entry->id + 1))->toThrow(CannotUpdateLockedPropertyException::class);
});

test('colors each status: watching and reading green, planning amber, on hold gray, dropped red and completed blue', function (?string $status, string $color) {
    $page = Livewire::test('pages::media-list.index')->instance();

    expect($page->statusColor($status))->toBe($color);
})->with([
    'watching' => ['watching', 'green'],
    'reading' => ['reading', 'green'],
    'planning' => ['planning', 'amber'],
    'on hold' => ['on_hold', 'zinc'],
    'dropped' => ['dropped', 'red'],
    'completed' => ['completed', 'blue'],
    'a status the provider made up' => ['rewatching', 'zinc'],
    'no status' => [null, 'zinc'],
]);
