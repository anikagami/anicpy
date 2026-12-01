<?php

use App\Enums\MediaType;
use App\Integrations\AniList\AniListEntryMapper;
use App\Integrations\Data\MediaList;
use App\Models\Connection;
use App\Models\ListEntry;
use App\Models\User;
use Livewire\Livewire;
use Tests\Support\AniListFixtures;
use Tests\Support\StoredVersions;

beforeEach(function () {
    $this->actingAs(User::factory()->create());
});

/**
 * Store AniList's manga as the current version of the manga list of a new AniList connection.
 *
 * @param  list<array<string, mixed>>  $items  Elements of a list's `entries`, for example from AniListFixtures::mangaEntry().
 */
function aniListMangaConnectionWith(array $items): Connection
{
    $connection = Connection::factory()->create(['provider' => 'anilist', 'username' => 'akira']);
    $stored = StoredVersions::store($connection, new MediaList(array_map(fn (array $item) => (new AniListEntryMapper)->map($item, MediaType::Manga), $items)), type: MediaType::Manga);
    $connection->ensureList(MediaType::Manga)->update(['current_version_id' => $stored->id]);

    return $connection;
}

test('lists the manga of an AniList account with the chapters and volumes read over their totals', function () {
    aniListMangaConnectionWith([
        AniListFixtures::mangaEntry(2, ['media.title.romaji' => 'Berserk', 'progress' => 120, 'progressVolumes' => 12, 'media.chapters' => 380, 'media.volumes' => 41]),
        AniListFixtures::mangaEntry(3, ['media.title.romaji' => 'Ongoing', 'progress' => 5, 'progressVolumes' => 1, 'media.chapters' => null, 'media.volumes' => null]),
    ]);

    Livewire::test('pages::media-list.index', ['type' => 'manga'])
        ->assertSee('Berserk')
        ->assertSee('Chapters')
        ->assertSee('Volumes')
        ->assertDontSee('Progress')
        ->assertSee('120 / 380')
        ->assertSee('12 / 41')
        ->assertSee('5 / ?')
        ->assertSee('1 / ?');
});

test('names the statuses AniList uses for a manga after reading', function () {
    aniListMangaConnectionWith([
        AniListFixtures::mangaEntry(1, ['status' => 'CURRENT']),
        AniListFixtures::mangaEntry(2, ['media.title.romaji' => 'Monster', 'status' => 'REPEATING']),
        AniListFixtures::mangaEntry(3, ['status' => 'PAUSED']),
        AniListFixtures::mangaEntry(4, ['status' => 'COMPLETED']),
        AniListFixtures::mangaEntry(5, ['status' => 'PLANNING']),
    ]);

    Livewire::test('pages::media-list.index', ['type' => 'manga'])
        ->assertSee('Reading (1)')
        ->assertSee('Rereading (1)')
        ->assertSee('On hold (1)')
        ->assertSee('Completed (1)')
        ->assertSee('Planning (1)')
        ->assertDontSeeText('COMPLETED')
        ->assertDontSeeText('PLANNING')
        ->set('status', 'REPEATING')
        ->assertSee('Monster')
        ->assertDontSee('Manga 1');
});

test('the detail view shows the chapters and volumes read, the rereads and the custom lists, and the details of the manga', function () {
    aniListMangaConnectionWith([AniListFixtures::mangaEntry(2, [
        'media.title.romaji' => 'Berserk',
        'media.chapters' => 40,
        'media.volumes' => 5,
        'progress' => 15,
        'progressVolumes' => 2,
        'repeat' => 2,
        'priority' => 1,
        'customLists' => ['Favorites' => true, 'Read later' => false, 'Art' => true],
        'notes' => 'Read it again in order',
    ])]);
    $entry = ListEntry::query()->sole();

    Livewire::test('pages::media-list.index', ['type' => 'manga'])
        ->call('show', $entry->id)
        ->assertSeeInOrder(['Chapters', '15 of 40 chapters'])
        ->assertSeeInOrder(['Volumes', '2 of 5 volumes'])
        ->assertSeeInOrder(['Rereads', '2'])
        ->assertSeeInOrder(['Priority', '1'])
        ->assertSeeInOrder(['Custom lists', '[Art, Favorites]'])
        ->assertSee('Read it again in order')
        ->assertSeeInOrder(['English title', 'Manga 2 English'])
        ->assertDontSee('episodes');
});
