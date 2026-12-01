<?php

use App\Integrations\AniList\AniListEntryFormat;
use App\Integrations\AniList\AniListProvider;
use App\Integrations\Data\ProviderCredentials;
use App\Integrations\Data\RemoteAccount;
use App\Integrations\Enums\AuthenticationFeature;
use App\Integrations\Exceptions\ProviderException;
use App\Integrations\Exceptions\ReauthorizationRequiredException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Support\AniListFixtures;

test('looks up the account by the access token and keys it by the ID, not the name', function () {
    Http::preventStrayRequests();
    Http::fake(['graphql.anilist.co' => Http::response(AniListFixtures::viewer())]);

    $provider = app(AniListProvider::class);

    expect($provider->identifier())->toBe('anilist')
        ->and($provider->capabilities()->supportsAuthenticationFeature(AuthenticationFeature::ExpiryReporting))->toBeTrue()
        ->and($provider->capabilities()->supportsAuthenticationFeature(AuthenticationFeature::CredentialRenewal))->toBeFalse()
        ->and($provider->entryFormat())->toBeInstanceOf(AniListEntryFormat::class)
        ->and($provider->fetchAccount(new ProviderCredentials('access-token-1')))->toEqual(new RemoteAccount('4242', 'akira'));
    Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer access-token-1') && $request->url() === 'https://graphql.anilist.co');
});

test('treats a token AniList does not know as needing reauthorization', function (Closure $response) {
    Http::preventStrayRequests();
    Http::fake(['graphql.anilist.co' => $response]);

    expect(fn () => app(AniListProvider::class)->fetchAccount(new ProviderCredentials('expired-token')))
        ->toThrow(ReauthorizationRequiredException::class);
})->with([
    'an HTTP 401' => [fn () => Http::response(['errors' => [['message' => 'Unauthorized.', 'status' => 401]]], 401)],
    'an invalid token error with another status' => [fn () => Http::response(['errors' => [['message' => 'Invalid token', 'status' => 400]], 'data' => null], 400)],
    'no viewer at all' => [fn () => Http::response(['data' => ['Viewer' => null]])],
]);

test('retrieves the list with one entry per anime, including ones only in a custom list', function () {
    AniListFixtures::fakeChunks([AniListFixtures::chunk([
        [AniListFixtures::entry(1), AniListFixtures::entry(2, ['status' => 'CURRENT', 'score' => 0, 'notes' => null])],
        [AniListFixtures::entry(1), AniListFixtures::entry(3, ['hiddenFromStatusLists' => true])],
    ])]);

    $list = app(AniListProvider::class)->fetchList(new ProviderCredentials('access-token-1'));

    expect($list->entries)->toHaveCount(3)
        ->and(array_map(fn ($entry) => $entry->providerMediaId, $list->entries))->toBe(['1', '2', '3'])
        ->and($list->entries[0]->title)->toBe('Anime 1')
        ->and($list->entries[0]->fields)->toBe([
            'titles' => ['romaji' => 'Anime 1', 'english' => 'Anime 1 English', 'native' => 'アニメ 1'],
            'synonyms' => ['Anime 1 Synonym'],
            'format' => 'TV',
            'episodes' => 12,
            'idMal' => 1001,
            'isAdult' => false,
            'status' => 'COMPLETED',
            'score' => 85,
            'progress' => 12,
            'repeat' => 1,
            'priority' => 2,
            'private' => false,
            'hiddenFromStatusLists' => false,
            'advancedScores' => ['Story' => 9, 'Characters' => 7.5, 'Visuals' => 0],
            'notes' => 'Loved it',
            'startedAt' => '2026-01-05',
            'completedAt' => '2026-03',
            'createdAt' => '2026-01-05T10:00:00+00:00',
            'updatedAt' => '2026-11-01T10:00:00+00:00',
        ])
        ->and($list->entries[2]->fields['hiddenFromStatusLists'])->toBeTrue();
    Http::assertSent(fn (Request $request) => str_contains($request['query'], 'MediaListCollection')
        && $request['variables'] === ['userId' => 4242, 'type' => 'ANIME', 'chunk' => 1, 'perChunk' => 500]);
});

test('reads chunk after chunk until AniList says that none follows', function () {
    AniListFixtures::fakeChunks([
        AniListFixtures::chunk([[AniListFixtures::entry(1)]], hasNextChunk: true),
        AniListFixtures::chunk([[AniListFixtures::entry(2)]]),
    ]);

    $list = app(AniListProvider::class)->fetchList(new ProviderCredentials('access-token-1'));

    expect($list)->toHaveCount(2);
    Http::assertSent(fn (Request $request) => str_contains($request['query'], 'MediaListCollection') && $request['variables']['chunk'] === 2);
});

test('asks for the chunks one second apart instead of all at once', function () {
    AniListFixtures::fakeChunks([
        AniListFixtures::chunk([[AniListFixtures::entry(1)]], hasNextChunk: true),
        AniListFixtures::chunk([[AniListFixtures::entry(2)]], hasNextChunk: true),
        AniListFixtures::chunk([[AniListFixtures::entry(3)]]),
    ]);

    app(AniListProvider::class)->fetchList(new ProviderCredentials('access-token-1'));

    Sleep::assertSequence(array_fill(0, 3, Sleep::for(1000)->milliseconds()));
});

test('repeats a request that failed where the list stopped, never from its first chunk', function () {
    AniListFixtures::fakeAnswers([
        [AniListFixtures::viewer()],
        [AniListFixtures::chunk([[AniListFixtures::entry(1)]], hasNextChunk: true)],
        [[], 429, ['Retry-After' => '3']],
        null,
        [AniListFixtures::chunk([[AniListFixtures::entry(2)]])],
    ]);

    $list = app(AniListProvider::class)->fetchList(new ProviderCredentials('access-token-1'));

    $chunks = Http::recorded()->map(fn (array $pair) => ((array) $pair[0]['variables'])['chunk'] ?? null)->all();
    expect($list)->toHaveCount(2)
        ->and($chunks)->toBe([null, 1, 2, 2, 2]);
    Sleep::assertSequence([Sleep::for(1000)->milliseconds(), Sleep::for(1000)->milliseconds(), Sleep::for(3)->seconds(), Sleep::for(5)->seconds()]);
});

test('gives up with what AniList said when waiting for it would pass the time a retrieval may take', function () {
    $this->freezeSecond();
    Sleep::fake(syncWithCarbon: true);
    AniListFixtures::fakeAnswers([
        [AniListFixtures::viewer()],
        [[], 429, ['Retry-After' => '90']],
        [[], 429, ['Retry-After' => '90']],
    ]);

    expect(fn () => app(AniListProvider::class)->fetchList(new ProviderCredentials('access-token-1')))
        ->toThrow(ProviderException::class, 'AniList is limiting the rate of requests.');
    Http::assertSentCount(3);
    Sleep::assertSequence([Sleep::for(1000)->milliseconds(), Sleep::for(90)->seconds()]);
});

test('accepts an account with no entries', function () {
    AniListFixtures::fakeChunks([AniListFixtures::chunk([])]);

    expect(app(AniListProvider::class)->fetchList(new ProviderCredentials('access-token-1')))->toHaveCount(0);
});

test('never returns a list it cannot verify as complete', function (array $chunks) {
    AniListFixtures::fakeChunks($chunks);

    expect(fn () => app(AniListProvider::class)->fetchList(new ProviderCredentials('access-token-1')))
        ->toThrow(ProviderException::class);
})->with([
    'an anime that comes back with different details' => [[AniListFixtures::chunk([[AniListFixtures::entry(1)], [AniListFixtures::entry(1, ['score' => 9])]])]],
    'no word on whether a chunk follows' => [[['data' => ['MediaListCollection' => ['lists' => []]]]]],
    'a GraphQL error' => [[['errors' => [['message' => 'secret detail']], 'data' => null]]],
    'an entry with an impossible date' => [[AniListFixtures::chunk([[AniListFixtures::entry(1, ['startedAt' => ['year' => 2026, 'month' => 2, 'day' => 31]])]])]],
    'an entry with a score above 100' => [[AniListFixtures::chunk([[AniListFixtures::entry(1, ['score' => 101])]])]],
    'an entry with advanced scores that are not numbers' => [[AniListFixtures::chunk([[AniListFixtures::entry(1, ['advancedScores' => ['Story' => 'high']])]])]],
]);

test('its entry format reads no score as none and keeps the advanced scores as a sorted map of the criteria that are scored', function () {
    $format = new AniListEntryFormat;
    $fields = $format->normalize(['score' => 0, 'advancedScores' => ['Story' => 9, 'Characters' => 0.0, 'Audio' => 7.5], 'progress' => null]);
    $unscored = $format->normalize(['score' => 85, 'advancedScores' => ['Story' => 0]]);

    expect($fields['score'])->toBeNull()
        ->and($fields['advancedScores'])->toBe(['Audio' => 7.5, 'Story' => 9.0])
        ->and($fields['progress'])->toBe(0)
        ->and($unscored['score'])->toBe(85.0)
        ->and($unscored['advancedScores'])->toBeNull()
        ->and($format->normalize($fields))->toBe($fields)
        ->and($format->comparedFields($fields))->not->toHaveKeys(['createdAt', 'updatedAt', 'title']);
});
