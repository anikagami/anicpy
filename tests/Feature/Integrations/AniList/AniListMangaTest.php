<?php

use App\Backup\CanonicalEntry;
use App\Backup\ContentHasher;
use App\Backup\ListCanonicalizer;
use App\Enums\MediaType;
use App\Integrations\AniList\AniListEntryFormat;
use App\Integrations\AniList\AniListEntryMapper;
use App\Integrations\AniList\AniListProvider;
use App\Integrations\Data\MediaEntry;
use App\Integrations\Data\ProviderCredentials;
use App\Integrations\Enums\ListField;
use App\Integrations\Exceptions\ProviderException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\AniListFixtures;

/**
 * Get a manga entry in its canonical form, as a backup stores it.
 *
 * @param  array<string, mixed>  $overrides
 */
function canonicalAniListManga(array $overrides = []): CanonicalEntry
{
    $entry = (new AniListEntryMapper)->map(AniListFixtures::mangaEntry(20, $overrides), MediaType::Manga);

    return (new ListCanonicalizer)->entry(new AniListEntryFormat(MediaType::Manga), $entry);
}

test('maps the manga and the personal data of an entry to one flat record in the names of the API', function () {
    $entry = (new AniListEntryMapper)->map(AniListFixtures::mangaEntry(2), MediaType::Manga);

    expect($entry)->toBeInstanceOf(MediaEntry::class)
        ->and($entry->providerMediaId)->toBe('2')
        ->and($entry->title)->toBe('Manga 2')
        ->and($entry->fields)->toBe([
            'titles' => ['romaji' => 'Manga 2', 'english' => 'Manga 2 English', 'native' => 'マンガ 2'],
            'synonyms' => ['Manga 2 Synonym'],
            'format' => 'MANGA',
            'chapters' => 40,
            'volumes' => 5,
            'idMal' => 1002,
            'isAdult' => false,
            'status' => 'CURRENT',
            'score' => 85,
            'progress' => 15,
            'progressVolumes' => 2,
            'repeat' => 1,
            'priority' => 2,
            'private' => false,
            'hiddenFromStatusLists' => false,
            'customLists' => ['Favorites' => true, 'Read later' => false, 'Art' => true],
            'advancedScores' => ['Story' => 9, 'Characters' => 7.5, 'Visuals' => 0],
            'notes' => 'Loved it',
            'startedAt' => '2026-01-05',
            'completedAt' => '2026-03',
            'createdAt' => '2026-01-05T10:00:00+00:00',
            'updatedAt' => '2026-11-01T10:00:00+00:00',
        ]);
});

test('keeps an anime record free of the fields only a manga has', function () {
    $item = AniListFixtures::entry(1, ['media.chapters' => 40, 'media.volumes' => 5, 'progressVolumes' => 2, 'customLists' => ['Favorites' => true]]);

    $entry = (new AniListEntryMapper)->map($item);
    $normalized = (new AniListEntryFormat)->normalize($entry->fields);

    expect($entry->fields)->not->toHaveKeys(['chapters', 'volumes', 'progressVolumes', 'customLists'])
        ->and($entry->fields)->toHaveKey('episodes')
        ->and($normalized)->not->toHaveKeys(['chapters', 'volumes', 'progressVolumes', 'customLists']);
});

test('rejects a manga entry that does not have the expected shape instead of repairing it', function (array $overrides) {
    expect(fn () => (new AniListEntryMapper)->map(AniListFixtures::mangaEntry(1, $overrides), MediaType::Manga))
        ->toThrow(ProviderException::class, 'AniList returned a list entry with an invalid');
})->with([
    'custom lists that are a list of names' => [['customLists' => ['Favorites']]],
    'custom lists that are text' => [['customLists' => 'Favorites']],
    'a custom list that is neither in nor out' => [['customLists' => ['Favorites' => 'yes']]],
    'volumes read that are text' => [['progressVolumes' => '2']],
    'a negative chapter total' => [['media.chapters' => -1]],
    'a volume total that is text' => [['media.volumes' => '5']],
]);

test('reads a manga without custom lists, volumes read or totals', function () {
    $entry = canonicalAniListManga(['customLists' => null, 'progressVolumes' => null, 'media.chapters' => null, 'media.volumes' => null]);

    expect($entry->fields['customLists'])->toBe([])
        ->and($entry->fields['progressVolumes'])->toBe(0)
        ->and($entry->fields['chapters'])->toBeNull()
        ->and($entry->fields['volumes'])->toBeNull();
});

test('keeps the names of the custom lists a manga is in, sorted, and accepts them again as they are stored', function () {
    $format = new AniListEntryFormat(MediaType::Manga);

    $fields = $format->normalize(['customLists' => ['Read later' => false, 'Favorites' => true, 'Art' => true, '2024' => true]]);

    expect($fields['customLists'])->toBe(['2024', 'Art', 'Favorites'])
        ->and($format->normalize($fields))->toBe($fields);
});

test('compares the account\'s own data and ignores the details of the manga itself', function () {
    $hasher = new ContentHasher;
    $baseline = $hasher->hashInput(canonicalAniListManga());

    expect($hasher->hashInput(canonicalAniListManga(['media.chapters' => 41, 'media.title.romaji' => 'Renamed', 'updatedAt' => 1830000000])))->toBe($baseline)
        ->and($hasher->hashInput(canonicalAniListManga(['customLists' => ['Art' => true, 'Read later' => false, 'Favorites' => true]])))->toBe($baseline)
        ->and($hasher->hashInput(canonicalAniListManga(['progress' => 16])))->not->toBe($baseline)
        ->and($hasher->hashInput(canonicalAniListManga(['progressVolumes' => 3])))->not->toBe($baseline)
        ->and($hasher->hashInput(canonicalAniListManga(['customLists' => ['Favorites' => true, 'Read later' => true, 'Art' => true]])))->not->toBe($baseline)
        ->and($hasher->hashInput(canonicalAniListManga(['customLists' => ['Favorites' => true, 'Read later' => false, 'Art' => false]])))->not->toBe($baseline);
});

test('finds the list fields under the names AniList gives them', function (MediaType $type, array $paths) {
    $format = new AniListEntryFormat($type);

    expect(collect(ListField::cases())->mapWithKeys(fn (ListField $field) => [$field->value => $format->path($field)])->all())->toBe($paths);
})->with([
    'an anime counts episodes' => [MediaType::Anime, [
        'status' => 'status',
        'score' => 'score',
        'episodes_watched' => 'progress',
        'episodes_total' => 'episodes',
        'chapters_read' => null,
        'chapters_total' => null,
        'volumes_read' => null,
        'volumes_total' => null,
        'started_at' => 'startedAt',
        'completed_at' => 'completedAt',
        'notes' => 'notes',
    ]],
    'a manga counts chapters and volumes' => [MediaType::Manga, [
        'status' => 'status',
        'score' => 'score',
        'episodes_watched' => null,
        'episodes_total' => null,
        'chapters_read' => 'progress',
        'chapters_total' => 'chapters',
        'volumes_read' => 'progressVolumes',
        'volumes_total' => 'volumes',
        'started_at' => 'startedAt',
        'completed_at' => 'completedAt',
        'notes' => 'notes',
    ]],
]);

test('declares only details that its own record holds', function (MediaType $type, Closure $item) {
    $format = new AniListEntryFormat($type);
    $fields = (new ListCanonicalizer)->entry($format, (new AniListEntryMapper)->map($item(), $type))->fields;

    foreach ([...array_keys($format->personalDetails()), ...array_keys($format->mediaDetails())] as $path) {
        expect(data_get($fields, $path, 'missing'))->not->toBe('missing');
    }
})->with([
    'anime' => [MediaType::Anime, fn () => AniListFixtures::entry(1)],
    'manga' => [MediaType::Manga, fn () => AniListFixtures::mangaEntry(1)],
]);

test('words what a manga repeats as rereads and shows its custom lists, which an anime does not keep', function () {
    $anime = new AniListEntryFormat;
    $manga = new AniListEntryFormat(MediaType::Manga);

    expect($anime->personalDetails())->toHaveKey('repeat', 'Rewatches')->not->toHaveKey('customLists')
        ->and($manga->personalDetails())->toHaveKey('repeat', 'Rereads')->toHaveKey('customLists', 'Custom lists');
});

test('says that it supplies anime and manga, with a format for each', function () {
    $provider = app(AniListProvider::class);

    expect($provider->capabilities()->mediaTypes)->toBe([MediaType::Anime, MediaType::Manga])
        ->and($provider->capabilities()->supportsListField(ListField::ChaptersRead))->toBeTrue()
        ->and($provider->capabilities()->supportsListField(ListField::VolumesTotal))->toBeTrue()
        ->and($provider->entryFormat(MediaType::Manga)->path(ListField::VolumesRead))->toBe('progressVolumes')
        ->and($provider->entryFormat(MediaType::Anime)->path(ListField::VolumesRead))->toBeNull();
});

test('asks for the fields of the kind of list it retrieves and nothing else', function (MediaType $type, string $graphQlType, array $asked, array $notAsked) {
    AniListFixtures::fakeChunks([AniListFixtures::chunk([])]);

    app(AniListProvider::class)->fetchList(new ProviderCredentials('access-token-1'), $type);

    Http::assertSent(fn (Request $request) => str_contains($request['query'], 'MediaListCollection')
        && $request['variables'] === ['userId' => 4242, 'type' => $graphQlType, 'chunk' => 1, 'perChunk' => 500]
        && ! str_contains($request['query'], '%')
        && collect($asked)->every(fn (string $field) => str_contains($request['query'], $field))
        && collect($notAsked)->every(fn (string $field) => ! str_contains($request['query'], $field)));
})->with([
    'anime' => [MediaType::Anime, 'ANIME', ['episodes', 'progress'], ['chapters', 'volumes', 'progressVolumes', 'customLists']],
    'manga' => [MediaType::Manga, 'MANGA', ['chapters', 'volumes', 'progressVolumes', 'customLists'], ['episodes']],
]);

test('retrieves the manga list with one entry per manga, including ones only in a custom list', function () {
    AniListFixtures::fakeChunks([AniListFixtures::chunk([
        [AniListFixtures::mangaEntry(1), AniListFixtures::mangaEntry(2, ['status' => 'REPEATING'])],
        [AniListFixtures::mangaEntry(1), AniListFixtures::mangaEntry(3, ['hiddenFromStatusLists' => true])],
    ])]);

    $list = app(AniListProvider::class)->fetchList(new ProviderCredentials('access-token-1'), MediaType::Manga);

    expect(array_map(fn (MediaEntry $entry) => $entry->providerMediaId, $list->entries))->toBe(['1', '2', '3'])
        ->and($list->entries[0]->title)->toBe('Manga 1')
        ->and($list->entries[0]->fields)->toHaveKeys(['chapters', 'volumes', 'progressVolumes', 'customLists'])->not->toHaveKey('episodes')
        ->and($list->entries[1]->fields['status'])->toBe('REPEATING')
        ->and($list->entries[2]->fields['hiddenFromStatusLists'])->toBeTrue();
});

test('rejects a manga list in which a manga comes back with different details', function () {
    AniListFixtures::fakeChunks([AniListFixtures::chunk([
        [AniListFixtures::mangaEntry(1)],
        [AniListFixtures::mangaEntry(1, ['progressVolumes' => 3])],
    ])]);

    expect(fn () => app(AniListProvider::class)->fetchList(new ProviderCredentials('access-token-1'), MediaType::Manga))
        ->toThrow(ProviderException::class, 'a manga appears more than once with different details');
});
