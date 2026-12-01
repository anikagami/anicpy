<?php

use App\Integrations\Data\MediaList;
use App\Integrations\Enums\ListField;
use App\Integrations\MyAnimeList\MyAnimeListEntryMapper;
use App\Models\Connection;
use App\Models\ListEntry;
use App\Models\User;
use Livewire\Livewire;
use Tests\Support\MyAnimeListFixtures;
use Tests\Support\StoredVersions;

beforeEach(function () {
    $this->actingAs(User::factory()->create());
});

/**
 * Store MyAnimeList's list entries as the current version of a new MyAnimeList connection.
 *
 * @param  list<array<string, mixed>>  $items  Elements of the API's `data` array, for example from MyAnimeListFixtures::entry().
 */
function myAnimeListConnectionWith(array $items): Connection
{
    $connection = Connection::factory()->create(['provider' => 'mal', 'username' => 'akira']);
    $stored = StoredVersions::store($connection, new MediaList(array_map((new MyAnimeListEntryMapper)->map(...), $items)));
    $connection->ensureList()->update(['current_version_id' => $stored->id]);

    return $connection;
}

test('lists an entry with MyAnimeList\'s own status, progress and score', function () {
    myAnimeListConnectionWith([
        MyAnimeListFixtures::entry(20, ['node.title' => 'Naruto', 'node.num_episodes' => 220, 'list_status.status' => 'watching', 'list_status.num_episodes_watched' => 120, 'list_status.score' => 9]),
        MyAnimeListFixtures::entry(21, ['node.title' => 'Unfinished', 'node.num_episodes' => 0, 'list_status.num_episodes_watched' => 5, 'list_status.score' => 0]),
    ]);

    Livewire::test('pages::media-list.index')
        ->assertSee('Naruto')
        ->assertSee('Watching')
        ->assertSee('120 / 220')
        ->assertSee('5 / ?')
        ->assertSeeHtml('data-test="entry-20"');
});

test('shows no score for an entry MyAnimeList has no score for', function () {
    myAnimeListConnectionWith([MyAnimeListFixtures::entry(21, ['list_status.score' => 0])]);

    $page = Livewire::test('pages::media-list.index');
    $entry = ListEntry::query()->sole();

    expect($page->instance()->value($entry, ListField::Score))->toBeNull();
});

test('searches the titles and the comments', function () {
    myAnimeListConnectionWith([
        MyAnimeListFixtures::entry(1, ['node.title' => 'Cowboy Bebop', 'list_status.comments' => '']),
        MyAnimeListFixtures::entry(2, ['node.title' => 'Trigun', 'list_status.comments' => 'Rewatch with friends']),
        MyAnimeListFixtures::entry(3, ['node.title' => 'Monster', 'list_status.comments' => '']),
    ]);

    Livewire::test('pages::media-list.index')
        ->set('search', 'bebop')
        ->assertSee('Cowboy Bebop')->assertDontSee('Trigun')->assertDontSee('Monster')
        ->set('search', 'FRIENDS')
        ->assertSee('Trigun')->assertDontSee('Cowboy Bebop')
        ->set('search', 'nothing like this')
        ->assertSee('No entries match the search.');
});

test('filters by the status of the account\'s entry and counts each one', function () {
    myAnimeListConnectionWith([
        MyAnimeListFixtures::entry(1, ['node.title' => 'Cowboy Bebop', 'list_status.status' => 'watching']),
        MyAnimeListFixtures::entry(2, ['node.title' => 'Trigun', 'list_status.status' => 'completed']),
        MyAnimeListFixtures::entry(3, ['node.title' => 'Monster', 'list_status.status' => 'completed']),
    ]);

    $page = Livewire::test('pages::media-list.index')
        ->assertSee('Completed (2)')
        ->assertSee('Watching (1)')
        ->set('status', 'completed');

    $page->assertSee('Trigun')->assertSee('Monster')->assertDontSee('Cowboy Bebop');
    expect($page->instance()->statusCounts)->toBe(['completed' => 2, 'watching' => 1]);
});

test('sorts scores and progress as numbers, so that 10 comes after 9', function () {
    myAnimeListConnectionWith([
        MyAnimeListFixtures::entry(1, ['node.title' => 'Ten', 'list_status.score' => 10, 'list_status.num_episodes_watched' => 100]),
        MyAnimeListFixtures::entry(2, ['node.title' => 'Nine', 'list_status.score' => 9, 'list_status.num_episodes_watched' => 9]),
        MyAnimeListFixtures::entry(3, ['node.title' => 'Two', 'list_status.score' => 2, 'list_status.num_episodes_watched' => 20]),
    ]);
    $titles = fn ($page) => $page->instance()->entries->pluck('title')->all();

    $page = Livewire::test('pages::media-list.index');

    $page->call('sort', 'score');
    expect($titles($page))->toBe(['Two', 'Nine', 'Ten']);

    $page->call('sort', 'score');
    expect($titles($page))->toBe(['Ten', 'Nine', 'Two']);

    $page->call('sort', 'progress');
    expect($titles($page))->toBe(['Nine', 'Two', 'Ten']);
});

test('the detail view shows the rewatch details, priority and tags, the comments and the dates as MyAnimeList wrote them', function () {
    myAnimeListConnectionWith([MyAnimeListFixtures::entry(20, [
        'node.title' => 'Naruto',
        'list_status.is_rewatching' => true,
        'list_status.num_times_rewatched' => 2,
        'list_status.priority' => 1,
        'list_status.rewatch_value' => 5,
        'list_status.tags' => ['favorite', 'comfort'],
        'list_status.comments' => 'Watch again with friends',
        'list_status.start_date' => '2017-05',
        'list_status.finish_date' => '2018',
    ])]);
    $entry = ListEntry::query()->sole();

    Livewire::test('pages::media-list.index')
        ->call('show', $entry->id)
        ->assertSeeHtml('data-test="personal-rewatching"')
        ->assertSeeInOrder(['Rewatching', 'Yes'])
        ->assertSeeInOrder(['Times rewatched', '2'])
        ->assertSeeInOrder(['Rewatch value', '5'])
        ->assertSeeInOrder(['Priority', '1'])
        ->assertSeeInOrder(['Tags', '[comfort, favorite]'])
        ->assertSee('Watch again with friends')
        ->assertSeeInOrder(['Started', 'May 2017'])
        ->assertSeeInOrder(['Completed', '2018']);
});

test('the detail view shows the details of the anime under the names MyAnimeList gives them', function () {
    myAnimeListConnectionWith([MyAnimeListFixtures::entry(20, ['node.nsfw' => 'gray'])]);
    $entry = ListEntry::query()->sole();

    Livewire::test('pages::media-list.index')
        ->call('show', $entry->id)
        ->assertSeeInOrder(['English title', 'Anime 20 English'])
        ->assertDontSee('Airing status')
        ->assertSeeInOrder(['Adult content rating', 'gray'])
        ->assertDontSee('Synonyms');
});
