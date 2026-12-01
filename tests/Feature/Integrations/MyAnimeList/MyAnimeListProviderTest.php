<?php

use App\Integrations\Data\ProviderCredentials;
use App\Integrations\Data\RemoteAccount;
use App\Integrations\Enums\AuthenticationFeature;
use App\Integrations\Enums\ListField;
use App\Integrations\Exceptions\ProviderException;
use App\Integrations\Exceptions\ReauthorizationRequiredException;
use App\Integrations\MyAnimeList\MyAnimeListEntryFormat;
use App\Integrations\MyAnimeList\MyAnimeListProvider;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\MyAnimeListFixtures;

/**
 * Get the query parameters of a recorded request.
 *
 * @return array<string, string>
 */
function recordedQuery(Request $request): array
{
    parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

    return $query;
}

test('identifies the provider and declares what it supplies', function () {
    $provider = app(MyAnimeListProvider::class);

    expect($provider->identifier())->toBe('mal')
        ->and($provider->name())->toBe('MyAnimeList')
        ->and($provider->capabilities()->listFields)->toBe([
            ListField::Status,
            ListField::Score,
            ListField::EpisodesWatched,
            ListField::EpisodesTotal,
            ListField::ChaptersRead,
            ListField::ChaptersTotal,
            ListField::VolumesRead,
            ListField::VolumesTotal,
            ListField::StartedAt,
            ListField::CompletedAt,
            ListField::Notes,
        ])
        ->and($provider->capabilities()->supportsAuthenticationFeature(AuthenticationFeature::CredentialRenewal))->toBeTrue()
        ->and($provider->entryFormat())->toBeInstanceOf(MyAnimeListEntryFormat::class);
});

test('looks up the account by the access token and keys it by the ID, not the name', function () {
    Http::preventStrayRequests();
    Http::fake(['api.myanimelist.net/v2/users/@me' => Http::response(MyAnimeListFixtures::profile())]);

    $account = app(MyAnimeListProvider::class)->fetchAccount(new ProviderCredentials('access-token-1'));

    Http::assertSent(fn (Request $request) => $request->method() === 'GET'
        && $request->url() === 'https://api.myanimelist.net/v2/users/@me'
        && $request->hasHeader('Authorization', 'Bearer access-token-1'));
    expect($account)->toEqual(new RemoteAccount('4242', 'akira'));
});

test('rejects a profile without an account ID and name', function (array $overrides) {
    Http::preventStrayRequests();
    Http::fake(['api.myanimelist.net/v2/users/@me' => Http::response(MyAnimeListFixtures::profile($overrides))]);

    expect(fn () => app(MyAnimeListProvider::class)->fetchAccount(new ProviderCredentials('access-token-1')))
        ->toThrow(ProviderException::class, 'MyAnimeList returned a profile without an account ID and name.');
})->with([
    'no ID' => [['id' => null]],
    'an ID that is text' => [['id' => '4242']],
    'no name' => [['name' => null]],
    'a blank name' => [['name' => ' ']],
]);

test('a rejected access token requires a fresh authorization', function () {
    Http::preventStrayRequests();
    Http::fake(['api.myanimelist.net/v2/users/@me' => Http::response(['error' => 'invalid_token'], 401)]);

    expect(fn () => app(MyAnimeListProvider::class)->fetchAccount(new ProviderCredentials('access-token-1')))
        ->toThrow(ReauthorizationRequiredException::class, 'MyAnimeList rejected the access token.');
});

test('any other failure of the API is reported by status alone, without the body or the token', function (int $status) {
    Http::preventStrayRequests();
    Http::fake(['api.myanimelist.net/v2/users/@me' => Http::response(['message' => 'secret-body access-token-1'], $status)]);
    $thrown = null;

    try {
        app(MyAnimeListProvider::class)->fetchAccount(new ProviderCredentials('access-token-1'));
    } catch (ProviderException $exception) {
        $thrown = $exception;
    }

    expect($thrown)->not->toBeInstanceOf(ReauthorizationRequiredException::class)
        ->and($thrown->getMessage())->toBe("MyAnimeList responded with HTTP {$status}.");
})->with([
    'forbidden' => [403],
    'too many requests' => [429],
    'server error' => [500],
]);

test('fails with a sanitized error when MyAnimeList cannot be reached', function () {
    Http::preventStrayRequests();
    Http::fake(['api.myanimelist.net/v2/users/@me' => Http::failedConnection()]);

    expect(fn () => app(MyAnimeListProvider::class)->fetchAccount(new ProviderCredentials('access-token-1')))
        ->toThrow(ProviderException::class, 'MyAnimeList could not be reached.');
});

test('asks for every status, adult entries and every personal field in pages of 1000', function () {
    Http::preventStrayRequests();
    Http::fake(['api.myanimelist.net/v2/users/@me/animelist*' => Http::response(MyAnimeListFixtures::listPage([MyAnimeListFixtures::entry(1)]))]);

    app(MyAnimeListProvider::class)->fetchList(new ProviderCredentials('access-token-1'));

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => $request->method() === 'GET'
        && str_starts_with($request->url(), 'https://api.myanimelist.net/v2/users/@me/animelist?')
        && $request->hasHeader('Authorization', 'Bearer access-token-1')
        && recordedQuery($request) === [
            'fields' => 'alternative_titles,media_type,num_episodes,nsfw,list_status{status,score,num_episodes_watched,is_rewatching,start_date,finish_date,priority,num_times_rewatched,rewatch_value,tags,comments,updated_at}',
            'limit' => '1000',
            'offset' => '0',
            'nsfw' => 'true',
        ]);
});

test('returns every entry of a list that fits one page', function () {
    Http::preventStrayRequests();
    Http::fake(['api.myanimelist.net/v2/users/@me/animelist*' => Http::response(MyAnimeListFixtures::listPage([
        MyAnimeListFixtures::entry(5),
        MyAnimeListFixtures::entry(9, ['list_status.status' => 'watching']),
    ]))]);

    $list = app(MyAnimeListProvider::class)->fetchList(new ProviderCredentials('access-token-1'));

    expect($list)->toHaveCount(2)
        ->and(array_map(fn ($entry) => $entry->providerMediaId, $list->entries))->toBe(['5', '9'])
        ->and($list->entries[1]->fields['status'])->toBe('watching');
});

test('an account with no entries is a complete, empty list', function () {
    Http::preventStrayRequests();
    Http::fake(['api.myanimelist.net/v2/users/@me/animelist*' => Http::response(MyAnimeListFixtures::listPage([]))]);

    expect(app(MyAnimeListProvider::class)->fetchList(new ProviderCredentials('access-token-1')))->toHaveCount(0);
});

test('reads the next page from the offset of the next link, and sends the token only to the API', function () {
    Http::preventStrayRequests();
    Http::fake([
        'api.myanimelist.net/v2/users/@me/animelist*' => Http::sequence()
            ->push(MyAnimeListFixtures::listPage([MyAnimeListFixtures::entry(1), MyAnimeListFixtures::entry(2)], nextOffset: 1000))
            ->push(array_merge(MyAnimeListFixtures::listPage([MyAnimeListFixtures::entry(3)], nextOffset: 2000), ['paging' => ['next' => 'https://evil.test/steal?offset=2000']]))
            ->push(MyAnimeListFixtures::listPage([MyAnimeListFixtures::entry(4)])),
    ]);

    $list = app(MyAnimeListProvider::class)->fetchList(new ProviderCredentials('access-token-1'));

    $requests = Http::recorded()->map(fn (array $pair) => $pair[0]);
    expect(array_map(fn ($entry) => $entry->providerMediaId, $list->entries))->toBe(['1', '2', '3', '4'])
        ->and($requests->map(fn (Request $request) => recordedQuery($request)['offset'])->all())->toBe(['0', '1000', '2000'])
        ->and($requests->every(fn (Request $request) => str_starts_with($request->url(), 'https://api.myanimelist.net/v2/')))->toBeTrue();
});

test('a page that fails to arrive leaves no partial list behind', function () {
    Http::preventStrayRequests();
    Http::fake([
        'api.myanimelist.net/v2/users/@me/animelist*' => Http::sequence()
            ->push(MyAnimeListFixtures::listPage([MyAnimeListFixtures::entry(1)], nextOffset: 1000))
            ->push(['error' => 'server'], 500),
    ]);

    expect(fn () => app(MyAnimeListProvider::class)->fetchList(new ProviderCredentials('access-token-1')))
        ->toThrow(ProviderException::class, 'MyAnimeList responded with HTTP 500.');
});

test('a token that is rejected part way through requires a fresh authorization', function () {
    Http::preventStrayRequests();
    Http::fake([
        'api.myanimelist.net/v2/users/@me/animelist*' => Http::sequence()
            ->push(MyAnimeListFixtures::listPage([MyAnimeListFixtures::entry(1)], nextOffset: 1000))
            ->push(['error' => 'invalid_token'], 401),
    ]);

    expect(fn () => app(MyAnimeListProvider::class)->fetchList(new ProviderCredentials('access-token-1')))
        ->toThrow(ReauthorizationRequiredException::class);
});

test('rejects a list that cannot be verified as complete', function (array $responses, string $message) {
    Http::preventStrayRequests();
    Http::fake(['api.myanimelist.net/v2/users/@me/animelist*' => Http::sequence($responses)]);

    expect(fn () => app(MyAnimeListProvider::class)->fetchList(new ProviderCredentials('access-token-1')))
        ->toThrow(ProviderException::class, $message);
})->with([
    'an anime on two pages' => [
        [
            MyAnimeListFixtures::listPage([MyAnimeListFixtures::entry(1)], nextOffset: 1000),
            MyAnimeListFixtures::listPage([MyAnimeListFixtures::entry(1)]),
        ],
        'an anime appears more than once',
    ],
    'an anime twice on one page' => [
        [MyAnimeListFixtures::listPage([MyAnimeListFixtures::entry(1), MyAnimeListFixtures::entry(1)])],
        'an anime appears more than once',
    ],
    'a next page that starts where this one did' => [
        [MyAnimeListFixtures::listPage([MyAnimeListFixtures::entry(1)], nextOffset: 0)],
        'the next page does not start further on',
    ],
    'a next link without an offset' => [
        [['data' => [MyAnimeListFixtures::entry(1)], 'paging' => ['next' => 'https://api.myanimelist.net/v2/users/@me/animelist?limit=1000']]],
        'the next page does not start further on',
    ],
    'a next link that is not text' => [
        [['data' => [MyAnimeListFixtures::entry(1)], 'paging' => ['next' => true]]],
        'MyAnimeList returned a list page that could not be read.',
    ],
    'no data' => [
        [['paging' => []]],
        'MyAnimeList returned a list page that could not be read.',
    ],
    'data that is not a list' => [
        [['data' => ['a' => MyAnimeListFixtures::entry(1)], 'paging' => []]],
        'MyAnimeList returned a list page that could not be read.',
    ],
    'no paging' => [
        [['data' => []]],
        'MyAnimeList returned a list page that could not be read.',
    ],
    'an entry of the wrong shape' => [
        [MyAnimeListFixtures::listPage([['node' => ['id' => 1]]])],
        'MyAnimeList returned a list entry with an invalid entry.',
    ],
]);

test('stops after the most pages a backup will read, so a faulty response cannot keep it requesting forever', function () {
    Http::preventStrayRequests();
    Http::fake(['api.myanimelist.net/v2/users/@me/animelist*' => function (Request $request) {
        $offset = (int) recordedQuery($request)['offset'];

        return Http::response(MyAnimeListFixtures::listPage([MyAnimeListFixtures::entry($offset + 1)], nextOffset: $offset + 1000));
    }]);

    expect(fn () => app(MyAnimeListProvider::class)->fetchList(new ProviderCredentials('access-token-1')))
        ->toThrow(ProviderException::class, 'there are more pages than a backup will read');
    Http::assertSentCount(200);
});
