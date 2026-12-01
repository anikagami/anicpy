<?php

use App\Enums\MediaType;
use App\Integrations\Data\MediaList;
use App\Integrations\MyAnimeList\MyAnimeListEntryMapper;
use App\Integrations\MyAnimeList\MyAnimeListMangaEntryMapper;
use App\Models\Connection;
use App\Models\ListEntry;
use App\Models\User;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\Support\CanonicalEntries;
use Tests\Support\MyAnimeListFixtures;
use Tests\Support\StoredVersions;

beforeEach(function () {
    $this->actingAs(User::factory()->create());
});

/**
 * Store MyAnimeList's manga as the current version of the manga list of a new MyAnimeList connection.
 *
 * @param  list<array<string, mixed>>  $items  Elements of the API's `data` array, for example from MyAnimeListFixtures::mangaEntry().
 * @param  array<string, mixed>  $attributes
 */
function myAnimeListMangaConnectionWith(array $items, array $attributes = []): Connection
{
    $connection = Connection::factory()->create(array_merge(['provider' => 'mal', 'username' => 'akira'], $attributes));
    $stored = StoredVersions::store($connection, new MediaList(array_map((new MyAnimeListMangaEntryMapper)->map(...), $items)), type: MediaType::Manga);
    $connection->ensureList(MediaType::Manga)->update(['current_version_id' => $stored->id]);

    return $connection;
}

/**
 * Get the titles the page lists, in the order it lists them.
 *
 * @return list<string>
 */
function listedMangaTitles($page): array
{
    return $page->instance()->entries->pluck('title')->all();
}

test('names the page after the list it browses', function (string $route, string $title) {
    $this->get(route($route))->assertOk()->assertSee($title.' - '.config('app.name'));
})->with([
    'anime' => ['anime-list.index', 'Anime list'],
    'manga' => ['manga-list.index', 'Manga list'],
]);

test('lists the manga of the account and never its anime, and the anime page lists the anime and never its manga', function () {
    $connection = myAnimeListMangaConnectionWith([MyAnimeListFixtures::mangaEntry(2, ['node.title' => 'Berserk'])]);
    $anime = StoredVersions::store($connection, new MediaList([(new MyAnimeListEntryMapper)->map(MyAnimeListFixtures::entry(20, ['node.title' => 'Naruto']))]));
    $connection->ensureList()->update(['current_version_id' => $anime->id]);

    Livewire::test('pages::media-list.index', ['type' => 'manga'])
        ->assertSee('Berserk')
        ->assertDontSee('Naruto')
        ->assertSeeHtml('data-test="entry-2"');

    Livewire::test('pages::media-list.index', ['type' => 'anime'])
        ->assertSee('Naruto')
        ->assertDontSee('Berserk');
});

test('shows the chapters and the volumes read over their totals, with a question mark where MyAnimeList does not know a total', function () {
    myAnimeListMangaConnectionWith([
        MyAnimeListFixtures::mangaEntry(2, ['node.title' => 'Berserk', 'node.num_chapters' => 380, 'node.num_volumes' => 41, 'list_status.num_chapters_read' => 120, 'list_status.num_volumes_read' => 12]),
        MyAnimeListFixtures::mangaEntry(3, ['node.title' => 'Ongoing', 'node.num_chapters' => 0, 'node.num_volumes' => 0, 'list_status.num_chapters_read' => 5, 'list_status.num_volumes_read' => 1]),
    ]);

    Livewire::test('pages::media-list.index', ['type' => 'manga'])
        ->assertSee('Chapters')
        ->assertSee('Volumes')
        ->assertDontSee('Progress')
        ->assertSee('120 / 380')
        ->assertSee('12 / 41')
        ->assertSee('5 / ?')
        ->assertSee('1 / ?');
});

test('sorts chapters and volumes as numbers, and ignores a column only the anime list has', function () {
    myAnimeListMangaConnectionWith([
        MyAnimeListFixtures::mangaEntry(1, ['node.title' => 'Ten', 'list_status.num_chapters_read' => 10, 'list_status.num_volumes_read' => 1]),
        MyAnimeListFixtures::mangaEntry(2, ['node.title' => 'Nine', 'list_status.num_chapters_read' => 9, 'list_status.num_volumes_read' => 30]),
        MyAnimeListFixtures::mangaEntry(3, ['node.title' => 'Hundred', 'list_status.num_chapters_read' => 100, 'list_status.num_volumes_read' => 2]),
    ]);

    $page = Livewire::test('pages::media-list.index', ['type' => 'manga'])->call('sort', 'chapters');
    expect(listedMangaTitles($page))->toBe(['Nine', 'Ten', 'Hundred']);

    $page->call('sort', 'chapters');
    expect(listedMangaTitles($page))->toBe(['Hundred', 'Ten', 'Nine']);

    $page->call('sort', 'volumes');
    expect(listedMangaTitles($page))->toBe(['Ten', 'Hundred', 'Nine']);

    $page->call('sort', 'progress');
    expect($page->get('sortBy'))->toBe('volumes');
});

test('filters by the status of the account\'s entry and names the one it is going through now Reading', function () {
    myAnimeListMangaConnectionWith([
        MyAnimeListFixtures::mangaEntry(1, ['node.title' => 'Berserk', 'list_status.status' => 'reading']),
        MyAnimeListFixtures::mangaEntry(2, ['node.title' => 'Monster', 'list_status.status' => 'plan_to_read']),
    ]);

    Livewire::test('pages::media-list.index', ['type' => 'manga'])
        ->assertSee('Reading (1)')
        ->assertSee('Plan to read (1)')
        ->set('status', 'plan_to_read')
        ->assertSee('Monster')
        ->assertDontSee('Berserk');
});

test('names the statuses that depend on the kind of list after it', function (string $type, string $status, string $label) {
    $page = Livewire::test('pages::media-list.index', ['type' => $type])->instance();

    expect($page->statusLabel($status))->toBe($label);
})->with([
    'anime, going through it now' => ['anime', 'current', 'Watching'],
    'anime, going through it again' => ['anime', 'repeating', 'Rewatching'],
    'manga, going through it now' => ['manga', 'current', 'Reading'],
    'manga, going through it again' => ['manga', 'repeating', 'Rereading'],
    'a status that is the same for both' => ['manga', 'paused', 'On hold'],
    'a status written in lower case with underscores' => ['manga', 'plan_to_read', 'Plan to read'],
    'a status written in upper case' => ['manga', 'COMPLETED', 'Completed'],
    'a status written in upper case, for an anime' => ['anime', 'PLANNING', 'Planning'],
]);

test('offers only the accounts whose provider supplies manga', function () {
    $anica = Connection::factory()->create(['provider' => 'anica', 'username' => 'aaa']);
    $mal = myAnimeListMangaConnectionWith([MyAnimeListFixtures::mangaEntry(2, ['node.title' => 'Berserk'])], ['username' => 'zzz']);

    $manga = Livewire::test('pages::media-list.index', ['type' => 'manga'])
        ->assertSet('connection', $mal->uuid)
        ->assertSee('Berserk');
    $anime = Livewire::test('pages::media-list.index', ['type' => 'anime']);

    expect($manga->instance()->connections->pluck('id')->all())->toBe([$mal->id])
        ->and($anime->instance()->connections->pluck('id')->all())->toBe([$anica->id, $mal->id]);
});

test('says which providers supply manga when no connected account does', function () {
    Connection::factory()->create(['provider' => 'anica']);

    Livewire::test('pages::media-list.index', ['type' => 'manga'])
        ->assertSeeHtml('data-test="no-accounts"')
        ->assertSee('None of the connected accounts supplies a manga list. Providers that do: MyAnimeList, AniList.')
        ->assertDontSee('No accounts are connected yet');
});

test('invites the administrator to connect an account when there is none', function () {
    Livewire::test('pages::media-list.index', ['type' => 'manga'])
        ->assertSee('No accounts are connected yet')
        ->assertSeeHtml('href="'.route('connections.index').'"');
});

test('keeps a manga list of a provider that is no longer registered, and leaves out an account of one that never had it', function () {
    $kept = Connection::factory()->create(['provider' => 'retired', 'username' => 'aaa']);
    $stored = StoredVersions::store($kept, new MediaList([CanonicalEntries::animeEntry(['providerMediaId' => '1', 'title' => 'Retired Manga'])]), type: MediaType::Manga);
    $kept->ensureList(MediaType::Manga)->update(['current_version_id' => $stored->id]);
    Connection::factory()->create(['provider' => 'retired', 'username' => 'bbb']);

    $page = Livewire::test('pages::media-list.index', ['type' => 'manga'])->assertSee('Retired Manga');

    expect($page->instance()->connections->pluck('id')->all())->toBe([$kept->id]);
});

test('says the manga list is not backed up for an account that does not back it up, and links to where it is turned on', function () {
    Connection::factory()->create(['provider' => 'mal']);

    Livewire::test('pages::media-list.index', ['type' => 'manga'])
        ->assertSeeHtml('data-test="list-off"')
        ->assertSee('The manga list is not backed up for this account.')
        ->assertSeeHtml('href="'.route('connections.index').'"')
        ->assertDontSeeHtml('data-test="entries"');
});

test('says the manga list has not been backed up yet when it is backed up but no backup has run', function () {
    $connection = Connection::factory()->create(['provider' => 'mal']);
    $connection->ensureList(MediaType::Manga);

    Livewire::test('pages::media-list.index', ['type' => 'manga'])
        ->assertSee('This account\'s manga list has not been backed up yet.')
        ->assertDontSeeHtml('data-test="list-off"');
});

test('keeps showing the last backup of a manga list that is switched off, and says it is no longer backed up', function () {
    $connection = myAnimeListMangaConnectionWith([MyAnimeListFixtures::mangaEntry(2, ['node.title' => 'Berserk'])]);
    $connection->ensureList(MediaType::Manga)->update(['enabled' => false]);

    Livewire::test('pages::media-list.index', ['type' => 'manga'])
        ->assertSee('Berserk')
        ->assertSeeHtml('data-test="list-off-note"')
        ->assertSee('The manga list is no longer backed up for this account. You are browsing its last backup.')
        ->assertDontSeeHtml('data-test="list-off"');
});

test('browses a manga list while the account is disconnected', function () {
    myAnimeListMangaConnectionWith([MyAnimeListFixtures::mangaEntry(2, ['node.title' => 'Berserk'])], ['status' => 'disconnected']);

    Livewire::test('pages::media-list.index', ['type' => 'manga'])
        ->assertSee('Berserk')
        ->assertSeeHtml('data-test="offline-note"');
});

test('the detail view shows the chapters and volumes read, the rereads, the priority and the tags, and the details of the manga', function () {
    myAnimeListMangaConnectionWith([MyAnimeListFixtures::mangaEntry(2, [
        'node.title' => 'Berserk',
        'node.num_chapters' => 40,
        'node.num_volumes' => 5,
        'node.nsfw' => 'black',
        'list_status.num_chapters_read' => 15,
        'list_status.num_volumes_read' => 2,
        'list_status.is_rereading' => true,
        'list_status.num_times_reread' => 2,
        'list_status.priority' => 1,
        'list_status.tags' => ['favorite', 'art'],
        'list_status.comments' => 'Read it again in order',
    ])]);
    $entry = ListEntry::query()->sole();

    Livewire::test('pages::media-list.index', ['type' => 'manga'])
        ->call('show', $entry->id)
        ->assertSeeInOrder(['Chapters', '15 of 40 chapters'])
        ->assertSeeInOrder(['Volumes', '2 of 5 volumes'])
        ->assertSeeInOrder(['Rereading', 'Yes'])
        ->assertSeeInOrder(['Times reread', '2'])
        ->assertSeeInOrder(['Priority', '1'])
        ->assertSeeInOrder(['Tags', '[art, favorite]'])
        ->assertSee('Read it again in order')
        ->assertSeeInOrder(['English title', 'Manga 2 English'])
        ->assertSeeInOrder(['Adult content rating', 'black'])
        ->assertDontSee('episodes');
});

test('the kind of list cannot be changed from the browser', function () {
    $page = Livewire::test('pages::media-list.index', ['type' => 'manga']);

    expect(fn () => $page->set('mediaType', 'anime'))->toThrow(CannotUpdateLockedPropertyException::class);
});

test('a kind of list that does not exist is not found', function () {
    Livewire::test('pages::media-list.index', ['type' => 'novel'])->assertNotFound();
});
