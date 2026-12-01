<?php

use App\Backup\CanonicalEntry;
use App\Backup\ContentHasher;
use App\Backup\ListCanonicalizer;
use App\Enums\MediaType;
use App\Integrations\Data\MediaEntry;
use App\Integrations\Data\ProviderCredentials;
use App\Integrations\Enums\ListField;
use App\Integrations\Exceptions\ProviderException;
use App\Integrations\MyAnimeList\MyAnimeListMangaEntryFormat;
use App\Integrations\MyAnimeList\MyAnimeListMangaEntryMapper;
use App\Integrations\MyAnimeList\MyAnimeListProvider;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\MyAnimeListFixtures;

/**
 * Get a manga entry in its canonical form, as a backup stores it.
 *
 * @param  array<string, mixed>  $overrides
 */
function canonicalMyAnimeListManga(array $overrides = []): CanonicalEntry
{
    $entry = (new MyAnimeListMangaEntryMapper)->map(MyAnimeListFixtures::mangaEntry(20, $overrides));

    return (new ListCanonicalizer)->entry(new MyAnimeListMangaEntryFormat, $entry);
}

test('maps the manga and the personal data of an entry to one flat record in the names of the API', function () {
    $entry = (new MyAnimeListMangaEntryMapper)->map(MyAnimeListFixtures::mangaEntry(2));

    expect($entry)->toBeInstanceOf(MediaEntry::class)
        ->and($entry->providerMediaId)->toBe('2')
        ->and($entry->title)->toBe('Manga 2')
        ->and($entry->fields)->toBe([
            'alternative_titles' => ['synonyms' => [], 'en' => 'Manga 2 English', 'ja' => 'マンガ 2'],
            'media_type' => 'manga',
            'num_volumes' => 5,
            'num_chapters' => 40,
            'nsfw' => 'white',
            'status' => 'reading',
            'score' => 9,
            'num_volumes_read' => 2,
            'num_chapters_read' => 15,
            'is_rereading' => false,
            'num_times_reread' => 1,
            'priority' => 2,
            'reread_value' => 3,
            'tags' => ['favorite', 'art'],
            'comments' => 'Great art',
            'start_date' => '2026-02-01',
            'finish_date' => null,
            'updated_at' => '2026-11-01T10:00:00+00:00',
        ]);
});

test('does not keep whether the manga is still being published, which says nothing about the list', function () {
    $entry = (new MyAnimeListMangaEntryMapper)->map(MyAnimeListFixtures::mangaEntry(1, ['node.status' => 'currently_publishing']));

    expect($entry->fields)->not->toHaveKey('publishing_status')
        ->and($entry->fields['status'])->toBe('reading');
});

test('rejects an entry that does not have the expected shape instead of repairing it', function (array $overrides) {
    expect(fn () => (new MyAnimeListMangaEntryMapper)->map(MyAnimeListFixtures::mangaEntry(1, $overrides)))
        ->toThrow(ProviderException::class, 'MyAnimeList returned a list entry with an invalid');
})->with([
    'a score above 10' => [['list_status.score' => 11]],
    'chapters read that are text' => [['list_status.num_chapters_read' => '15']],
    'a negative volume count' => [['node.num_volumes' => -1]],
    'a date that is not a date' => [['list_status.start_date' => 'May 2026']],
    'tags that are not a list' => [['list_status.tags' => 'favorite']],
]);

test('reads a count of 0 volumes or chapters as an unknown total, as it is for a manga that is still published', function () {
    $entry = canonicalMyAnimeListManga(['node.num_volumes' => 0, 'node.num_chapters' => 0, 'list_status.score' => 0]);

    expect($entry->fields['num_volumes'])->toBeNull()
        ->and($entry->fields['num_chapters'])->toBeNull()
        ->and($entry->fields['score'])->toBeNull();
});

test('compares the account\'s own data and ignores the details of the manga itself', function () {
    $hasher = new ContentHasher;
    $baseline = $hasher->hashInput(canonicalMyAnimeListManga());

    expect($hasher->hashInput(canonicalMyAnimeListManga(['node.num_chapters' => 41, 'node.title' => 'Renamed', 'list_status.updated_at' => '2027-01-01T00:00:00+00:00'])))->toBe($baseline)
        ->and($hasher->hashInput(canonicalMyAnimeListManga(['list_status.num_chapters_read' => 16])))->not->toBe($baseline)
        ->and($hasher->hashInput(canonicalMyAnimeListManga(['list_status.num_volumes_read' => 3])))->not->toBe($baseline)
        ->and($hasher->hashInput(canonicalMyAnimeListManga(['list_status.reread_value' => 5])))->not->toBe($baseline)
        ->and($hasher->hashInput(canonicalMyAnimeListManga(['list_status.tags' => ['art', 'favorite']])))->toBe($baseline);
});

test('finds the list fields under the names MyAnimeList gives them, with chapters and volumes and no episodes', function () {
    $format = new MyAnimeListMangaEntryFormat;

    expect(collect(ListField::cases())->mapWithKeys(fn (ListField $field) => [$field->value => $format->path($field)])->all())->toBe([
        'status' => 'status',
        'score' => 'score',
        'episodes_watched' => null,
        'episodes_total' => null,
        'chapters_read' => 'num_chapters_read',
        'chapters_total' => 'num_chapters',
        'volumes_read' => 'num_volumes_read',
        'volumes_total' => 'num_volumes',
        'started_at' => 'start_date',
        'completed_at' => 'finish_date',
        'notes' => 'comments',
    ]);
});

test('declares only details that its own record holds', function () {
    $format = new MyAnimeListMangaEntryFormat;
    $fields = canonicalMyAnimeListManga()->fields;

    foreach ([...array_keys($format->personalDetails()), ...array_keys($format->mediaDetails())] as $path) {
        expect(data_get($fields, $path, 'missing'))->not->toBe('missing');
    }
});

test('says that it supplies anime and manga, with a format for each', function () {
    $provider = app(MyAnimeListProvider::class);

    expect($provider->capabilities()->mediaTypes)->toBe([MediaType::Anime, MediaType::Manga])
        ->and($provider->entryFormat(MediaType::Manga))->toBeInstanceOf(MyAnimeListMangaEntryFormat::class)
        ->and($provider->entryFormat(MediaType::Anime))->not->toBeInstanceOf(MyAnimeListMangaEntryFormat::class);
});

test('retrieves the manga list from its own endpoint with the fields of a manga', function () {
    Http::preventStrayRequests();
    Http::fake(['api.myanimelist.net/v2/users/@me/mangalist*' => Http::response(MyAnimeListFixtures::listPage([MyAnimeListFixtures::mangaEntry(7)], endpoint: 'mangalist'))]);

    $list = app(MyAnimeListProvider::class)->fetchList(new ProviderCredentials('access-token-1'), MediaType::Manga);

    Http::assertSent(function (Request $request): bool {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return str_starts_with($request->url(), 'https://api.myanimelist.net/v2/users/@me/mangalist?')
            && $request->hasHeader('Authorization', 'Bearer access-token-1')
            && $query['nsfw'] === 'true'
            && str_contains($query['fields'], 'num_chapters_read')
            && str_contains($query['fields'], 'num_volumes')
            && ! str_contains($query['fields'], 'num_episodes');
    });
    Http::assertSentCount(1);
    expect($list)->toHaveCount(1)
        ->and($list->entries[0]->providerMediaId)->toBe('7');
});

test('reads every page of a manga list and rejects a manga that comes back twice', function () {
    Http::preventStrayRequests();
    Http::fake(['api.myanimelist.net/v2/users/@me/mangalist*' => Http::sequence()
        ->push(MyAnimeListFixtures::listPage([MyAnimeListFixtures::mangaEntry(1)], 1000, 'mangalist'))
        ->push(MyAnimeListFixtures::listPage([MyAnimeListFixtures::mangaEntry(1)], endpoint: 'mangalist')),
    ]);

    expect(fn () => app(MyAnimeListProvider::class)->fetchList(new ProviderCredentials('access-token-1'), MediaType::Manga))
        ->toThrow(ProviderException::class, 'a manga appears more than once');
});

test('does not ask the anime endpoint for the manga list or the other way around', function () {
    Http::preventStrayRequests();
    Http::fake([
        'api.myanimelist.net/v2/users/@me/animelist*' => Http::response(MyAnimeListFixtures::listPage([MyAnimeListFixtures::entry(1)])),
        'api.myanimelist.net/v2/users/@me/mangalist*' => Http::response(MyAnimeListFixtures::listPage([MyAnimeListFixtures::mangaEntry(2)], endpoint: 'mangalist')),
    ]);
    $provider = app(MyAnimeListProvider::class);

    $anime = $provider->fetchList(new ProviderCredentials('access-token-1'));
    $manga = $provider->fetchList(new ProviderCredentials('access-token-1'), MediaType::Manga);

    expect($anime->entries[0]->providerMediaId)->toBe('1')
        ->and($anime->entries[0]->fields)->toHaveKey('num_episodes')
        ->and($manga->entries[0]->providerMediaId)->toBe('2')
        ->and($manga->entries[0]->fields)->toHaveKey('num_chapters_read');
});
