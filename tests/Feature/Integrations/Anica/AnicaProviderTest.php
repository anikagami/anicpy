<?php

use App\Integrations\Anica\AnicaProvider;
use App\Integrations\Data\ProviderCredentials;
use App\Integrations\Enums\AuthenticationFeature;
use App\Integrations\Enums\ListField;
use App\Integrations\Exceptions\ProviderException;
use App\Integrations\Exceptions\ReauthorizationRequiredException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Support\AnicaFixtures;

beforeEach(function () {
    config()->set('integrations.anica.api_url', 'https://api.configured.test/v9');
});

test('looks up the account with the connection\'s own token on the configured API base', function () {
    Http::preventStrayRequests();
    Http::fake([
        'api.configured.test/v9/me' => Http::response(['data' => ['id' => 4821, 'username' => 'akira']]),
    ]);

    $account = app(AnicaProvider::class)->fetchAccount(new ProviderCredentials('token-of-akira'));

    expect($account->id)->toBe('4821')
        ->and($account->username)->toBe('akira');
    Http::assertSent(fn (Request $request) => $request->method() === 'GET'
        && $request->url() === 'https://api.configured.test/v9/me'
        && $request->header('Authorization') === ['Bearer token-of-akira']
        && $request->header('Accept') === ['application/json']);
});

test('keys the account by its ID so that a renamed account keeps its identity', function () {
    Http::preventStrayRequests();
    Http::fake([
        'api.configured.test/v9/me' => Http::sequence()
            ->push(['data' => ['id' => 4821, 'username' => 'akira']])
            ->push(['data' => ['id' => 4821, 'username' => 'akira-renamed']]),
    ]);
    $provider = app(AnicaProvider::class);

    $before = $provider->fetchAccount(new ProviderCredentials('token'));
    $after = $provider->fetchAccount(new ProviderCredentials('token'));

    expect($after->id)->toBe($before->id)
        ->and($after->username)->not->toBe($before->username);
});

test('rejects a profile without a usable account ID or username', function (array $body) {
    Http::preventStrayRequests();
    Http::fake(['api.configured.test/v9/me' => Http::response($body)]);

    expect(fn () => app(AnicaProvider::class)->fetchAccount(new ProviderCredentials('token')))
        ->toThrow(ProviderException::class, 'Anica returned a profile without an account ID and username.');
})->with([
    'no ID' => [['data' => ['username' => 'akira']]],
    'blank ID' => [['data' => ['id' => ' ', 'username' => 'akira']]],
    'null ID' => [['data' => ['id' => null, 'username' => 'akira']]],
    'array ID' => [['data' => ['id' => [4821], 'username' => 'akira']]],
    'string ID' => [['data' => ['id' => '4821', 'username' => 'akira']]],
    'no username' => [['data' => ['id' => 4821]]],
    'blank username' => [['data' => ['id' => 4821, 'username' => '']]],
    'name instead of username' => [['data' => ['id' => 4821, 'name' => 'akira']]],
    'profile not wrapped in data' => [['id' => 4821, 'username' => 'akira']],
    'empty profile' => [['data' => []]],
]);

test('requires reauthorization when Anica rejects the token, without exposing it', function () {
    Http::preventStrayRequests();
    Http::fake(['api.configured.test/v9/me' => Http::response(['message' => 'Unauthenticated.'], 401)]);

    $exception = null;

    try {
        app(AnicaProvider::class)->fetchAccount(new ProviderCredentials('secret-token-value'));
    } catch (ReauthorizationRequiredException $caught) {
        $exception = $caught;
    }

    expect($exception)->toBeInstanceOf(ReauthorizationRequiredException::class)
        ->and($exception->getMessage())->toBe('Anica rejected the access token.')
        ->and($exception->getMessage())->not->toContain('secret-token-value');
});

test('fails with a sanitized error when Anica errors, cannot be reached or returns unreadable data', function (callable $response, string $message) {
    Http::preventStrayRequests();
    Http::fake(['api.configured.test/v9/me' => $response()]);

    expect(fn () => app(AnicaProvider::class)->fetchAccount(new ProviderCredentials('secret-token-value')))
        ->toThrow(ProviderException::class, $message);
})->with([
    'server error' => [fn () => Http::response('<html>secret-token-value stack trace</html>', 500), 'Anica responded with HTTP 500.'],
    'connection failure' => [fn () => Http::failedConnection(), 'Anica could not be reached.'],
    'not JSON' => [fn () => Http::response('<html>maintenance</html>', 200), 'Anica returned a response that could not be read.'],
    'JSON list' => [fn () => Http::response([['id' => 1]], 200), 'Anica returned a response that could not be read.'],
]);

test('identifies itself and declares what Anica supplies', function () {
    $provider = app(AnicaProvider::class);
    $capabilities = $provider->capabilities();

    expect($provider->identifier())->toBe('anica')
        ->and($provider->name())->toBe('Anica')
        ->and($capabilities->listFields)->toBe([
            ListField::Status,
            ListField::EpisodesWatched,
            ListField::EpisodesTotal,
            ListField::StartedAt,
            ListField::CompletedAt,
            ListField::Notes,
        ])
        ->and($capabilities->supportsListField(ListField::Score))->toBeFalse()
        ->and($capabilities->supportsAuthenticationFeature(AuthenticationFeature::ExpiryReporting))->toBeTrue()
        ->and($capabilities->supportsAuthenticationFeature(AuthenticationFeature::CredentialRenewal))->toBeTrue()
        ->and($capabilities->retrievalNote)->toContain('mature-content setting')
        ->and($capabilities->retrievalNote)->toContain('appear as removed');
});

/**
 * Fake the list endpoint with the given pages, keyed by page number. A page is the body of a 200 response,
 * or a ready-made response such as an error.
 *
 * @param  array<int, mixed>  $pages
 */
function fakeAnicaListPages(array $pages): void
{
    Http::preventStrayRequests();
    Http::fake(['api.configured.test/v9/me/animelist*' => function (Request $request) use ($pages) {
        $page = $pages[(int) AnicaFixtures::query($request)['page']];

        return is_array($page) ? Http::response($page) : $page;
    }]);
}

test('retrieves the list from the configured API with the page size, includes and the account\'s own token', function () {
    fakeAnicaListPages([1 => AnicaFixtures::listResponse([AnicaFixtures::entryFor(7), AnicaFixtures::entryFor(9)])]);

    $list = app(AnicaProvider::class)->fetchList(new ProviderCredentials('token-of-akira'));

    expect($list)->toHaveCount(2)
        ->and($list->entries[0]->providerMediaId)->toBe('7')
        ->and($list->entries[1]->providerMediaId)->toBe('9');
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => $request->method() === 'GET'
        && str_starts_with($request->url(), 'https://api.configured.test/v9/me/animelist?')
        && AnicaFixtures::query($request) === ['page' => '1', 'per_page' => '500', 'include' => 'reminder,note']
        && $request->header('Authorization') === ['Bearer token-of-akira']);
});

test('walks every page in order and keeps the page size and includes on each request', function () {
    fakeAnicaListPages([
        1 => AnicaFixtures::listResponse([AnicaFixtures::entryFor(1), AnicaFixtures::entryFor(2)], page: 1, lastPage: 3, total: 5),
        2 => AnicaFixtures::listResponse([AnicaFixtures::entryFor(3), AnicaFixtures::entryFor(4)], page: 2, lastPage: 3, total: 5),
        3 => AnicaFixtures::listResponse([AnicaFixtures::entryFor(5)], page: 3, lastPage: 3, total: 5),
    ]);

    $list = app(AnicaProvider::class)->fetchList(new ProviderCredentials('token'));

    expect(array_map(fn ($entry) => $entry->providerMediaId, $list->entries))->toBe(['1', '2', '3', '4', '5']);
    $recorded = Http::recorded()->map(fn (array $pair) => AnicaFixtures::query($pair[0]))->all();
    expect($recorded)->toBe([
        ['page' => '1', 'per_page' => '500', 'include' => 'reminder,note'],
        ['page' => '2', 'per_page' => '500', 'include' => 'reminder,note'],
        ['page' => '3', 'per_page' => '500', 'include' => 'reminder,note'],
    ]);
});

test('rejects a list page whose entries or last page cannot be read', function (array $page) {
    fakeAnicaListPages([1 => $page]);

    expect(fn () => app(AnicaProvider::class)->fetchList(new ProviderCredentials('token')))
        ->toThrow(ProviderException::class, 'Anica returned a list page that could not be read.');
})->with([
    'no data' => [['meta' => ['last_page' => 1]]],
    'keyed data' => [['data' => ['a' => []], 'meta' => ['last_page' => 1]]],
    'no last page' => [['data' => []]],
    'text last page' => [['data' => [], 'meta' => ['last_page' => '1']]],
    'zero last page' => [['data' => [], 'meta' => ['last_page' => 0]]],
]);

test('never filters by status, so every status is retrieved and kept', function () {
    $statuses = ['planning', 'watching', 'on_hold', 'completed', 'dropped'];
    $entries = array_map(fn (string $status, int $index) => AnicaFixtures::entryFor($index + 1, ['status' => $status]), $statuses, array_keys($statuses));
    fakeAnicaListPages([
        1 => AnicaFixtures::listResponse(array_slice($entries, 0, 3), page: 1, lastPage: 2, total: 5),
        2 => AnicaFixtures::listResponse(array_slice($entries, 3), page: 2, lastPage: 2, total: 5),
    ]);

    $list = app(AnicaProvider::class)->fetchList(new ProviderCredentials('token'));

    expect(array_map(fn ($entry) => $entry->fields['status'], $list->entries))->toBe($statuses);
    Http::assertSent(fn (Request $request) => ! array_key_exists('status', AnicaFixtures::query($request)));
    Http::assertSentCount(2);
});

test('matches entries by their anime ID and leaves Anica\'s title ordering as received', function () {
    fakeAnicaListPages([
        1 => AnicaFixtures::listResponse([
            AnicaFixtures::entryFor(30, ['anime.title.ro' => 'Akira']),
            AnicaFixtures::entryFor(5, ['anime.title.ro' => 'Bleach']),
            AnicaFixtures::entryFor(12, ['anime.title.ro' => 'Clannad']),
        ]),
    ]);

    $list = app(AnicaProvider::class)->fetchList(new ProviderCredentials('token'));

    expect(array_map(fn ($entry) => $entry->providerMediaId, $list->entries))->toBe(['30', '5', '12'])
        ->and(array_map(fn ($entry) => $entry->title, $list->entries))->toBe(['Akira', 'Bleach', 'Clannad']);
});

/**
 * Get three pages of a five-entry list that agree with each other.
 *
 * @return array<int, array<string, mixed>>
 */
function agreeingAnicaPages(): array
{
    return [
        1 => AnicaFixtures::listResponse([AnicaFixtures::entryFor(1), AnicaFixtures::entryFor(2)], page: 1, lastPage: 3, total: 5),
        2 => AnicaFixtures::listResponse([AnicaFixtures::entryFor(3), AnicaFixtures::entryFor(4)], page: 2, lastPage: 3, total: 5),
        3 => AnicaFixtures::listResponse([AnicaFixtures::entryFor(5)], page: 3, lastPage: 3, total: 5),
    ];
}

test('rejects a list whose pagination does not add up and returns nothing', function (Closure $corrupt, string $reason) {
    fakeAnicaListPages($corrupt(agreeingAnicaPages()));

    expect(fn () => app(AnicaProvider::class)->fetchList(new ProviderCredentials('token')))
        ->toThrow(ProviderException::class, "Anica returned an incomplete or inconsistent list: {$reason}.");
})->with([
    'a repeated page' => [
        fn (array $pages) => array_replace($pages, [2 => $pages[1]]),
        'the pages are not consecutive',
    ],
    'a skipped page' => [
        fn (array $pages) => array_replace($pages, [2 => $pages[3]]),
        'the pages are not consecutive',
    ],
    'a total that changes' => [
        fn (array $pages) => array_replace($pages, [2 => AnicaFixtures::listResponse([AnicaFixtures::entryFor(3), AnicaFixtures::entryFor(4)], page: 2, lastPage: 3, total: 6)]),
        'the page count or total changed between pages',
    ],
    'a last page that changes' => [
        fn (array $pages) => array_replace($pages, [3 => AnicaFixtures::listResponse([AnicaFixtures::entryFor(5)], page: 3, lastPage: 4, total: 5)]),
        'the page count or total changed between pages',
    ],
    'a missing next link before the last page' => [
        fn (array $pages) => array_replace($pages, [1 => AnicaFixtures::listResponse([AnicaFixtures::entryFor(1), AnicaFixtures::entryFor(2)], page: 1, lastPage: 3, total: 5, links: ['next' => null])]),
        'the next link disagrees with the last page',
    ],
    'a next link after the last page' => [
        fn (array $pages) => array_replace($pages, [3 => AnicaFixtures::listResponse([AnicaFixtures::entryFor(5)], page: 3, lastPage: 3, total: 5, links: ['next' => 'https://api.default.test/v1/me/animelist?page=4'])]),
        'the next link disagrees with the last page',
    ],
    'the same anime on two pages' => [
        fn (array $pages) => array_replace($pages, [2 => AnicaFixtures::listResponse([AnicaFixtures::entryFor(2), AnicaFixtures::entryFor(4)], page: 2, lastPage: 3, total: 5)]),
        'an anime appears more than once',
    ],
    'the same anime twice on one page' => [
        fn (array $pages) => array_replace($pages, [1 => AnicaFixtures::listResponse([AnicaFixtures::entryFor(1), AnicaFixtures::entryFor(1)], page: 1, lastPage: 3, total: 5)]),
        'an anime appears more than once',
    ],
    'fewer entries than the total' => [
        fn (array $pages) => array_replace($pages, [3 => AnicaFixtures::listResponse([], page: 3, lastPage: 3, total: 5)]),
        'fewer entries arrived than the reported total',
    ],
    'more entries than the total' => [
        fn (array $pages) => array_replace($pages, [3 => AnicaFixtures::listResponse([AnicaFixtures::entryFor(5), AnicaFixtures::entryFor(6)], page: 3, lastPage: 3, total: 5)]),
        'there are more entries than the reported total',
    ],
]);

test('rejects a page that lacks a pagination signal or holds one of the wrong type', function (Closure $corrupt) {
    fakeAnicaListPages([1 => $corrupt(AnicaFixtures::listResponse([AnicaFixtures::entryFor(1)]))]);

    expect(fn () => app(AnicaProvider::class)->fetchList(new ProviderCredentials('token')))
        ->toThrow(ProviderException::class, 'Anica returned a list page that could not be read.');
})->with([
    'no links' => [fn (array $page) => Arr::except($page, 'links')],
    'no next key' => [fn (array $page) => Arr::except($page, 'links.next')],
    'blank next link' => [fn (array $page) => data_set($page, 'links.next', '')],
    'no current page' => [fn (array $page) => Arr::except($page, 'meta.current_page')],
    'text current page' => [fn (array $page) => data_set($page, 'meta.current_page', '1')],
    'no total' => [fn (array $page) => Arr::except($page, 'meta.total')],
    'text total' => [fn (array $page) => data_set($page, 'meta.total', '1')],
    'negative total' => [fn (array $page) => data_set($page, 'meta.total', -1)],
]);

test('stops at the first inconsistent page without requesting the rest', function () {
    fakeAnicaListPages(array_replace(agreeingAnicaPages(), [1 => AnicaFixtures::listResponse([AnicaFixtures::entryFor(1)], page: 1, lastPage: 3, total: 5, links: ['next' => null])]));

    expect(fn () => app(AnicaProvider::class)->fetchList(new ProviderCredentials('token')))->toThrow(ProviderException::class);
    Http::assertSentCount(1);
});

test('refuses to read an absurd number of pages', function () {
    fakeAnicaListPages([1 => AnicaFixtures::listResponse([AnicaFixtures::entryFor(1)], page: 1, lastPage: 1001, total: 500000)]);

    expect(fn () => app(AnicaProvider::class)->fetchList(new ProviderCredentials('token')))
        ->toThrow(ProviderException::class, 'there are more pages than a backup will read');
    Http::assertSentCount(1);
});

test('rejects the whole list when an entry on a later page is malformed', function () {
    $pages = agreeingAnicaPages();
    $pages[2] = AnicaFixtures::listResponse([AnicaFixtures::entryFor(3, ['watched_episodes' => 'many']), AnicaFixtures::entryFor(4)], page: 2, lastPage: 3, total: 5);
    fakeAnicaListPages($pages);

    expect(fn () => app(AnicaProvider::class)->fetchList(new ProviderCredentials('token')))
        ->toThrow(ProviderException::class, 'invalid watched_episodes');
});

test('the failure reason never repeats response content', function () {
    $pages = agreeingAnicaPages();
    $pages[2] = AnicaFixtures::listResponse([AnicaFixtures::entryFor(2, ['anime.title.ro' => 'Secret Title']), AnicaFixtures::entryFor(4)], page: 2, lastPage: 3, total: 5);
    fakeAnicaListPages($pages);

    try {
        app(AnicaProvider::class)->fetchList(new ProviderCredentials('token'));
    } catch (ProviderException $exception) {
        expect($exception->getMessage())->not->toContain('Secret Title')->not->toContain('anime 2');

        return;
    }

    $this->fail('The inconsistent list was accepted.');
});

test('accepts a complete empty list as the real state of an account without entries', function () {
    fakeAnicaListPages([1 => AnicaFixtures::listResponse([], page: 1, lastPage: 1, total: 0)]);

    $list = app(AnicaProvider::class)->fetchList(new ProviderCredentials('token'));

    expect($list)->toHaveCount(0)
        ->and($list->entries)->toBe([]);
    Http::assertSentCount(1);
});

test('rejects a page with entries beside a total of zero, as in the schema example', function () {
    fakeAnicaListPages([1 => [
        'data' => [AnicaFixtures::entryFor(1, ['reminder' => ['remind_at' => null, 'when_finished' => true]])],
        'links' => ['first' => null, 'last' => null, 'prev' => null, 'next' => null],
        'meta' => ['current_page' => 1, 'from' => null, 'last_page' => 1, 'links' => [], 'path' => null, 'per_page' => 0, 'to' => null, 'total' => 0],
    ]]);

    expect(fn () => app(AnicaProvider::class)->fetchList(new ProviderCredentials('token')))
        ->toThrow(ProviderException::class, 'a total of zero requires a single page without entries');
});

test('rejects an empty list that is not a single empty page or does not agree with itself', function (Closure $page, string $reason) {
    fakeAnicaListPages([1 => $page()]);

    expect(fn () => app(AnicaProvider::class)->fetchList(new ProviderCredentials('token')))
        ->toThrow(ProviderException::class, $reason);
})->with([
    'a zero total spread over several pages' => [
        fn () => AnicaFixtures::listResponse([], page: 1, lastPage: 2, total: 0),
        'a total of zero requires a single page without entries',
    ],
    'an empty page beside a positive total' => [
        fn () => AnicaFixtures::listResponse([], page: 1, lastPage: 1, total: 3),
        'fewer entries arrived than the reported total',
    ],
    'an empty final page with a next link' => [
        fn () => AnicaFixtures::listResponse([], page: 1, lastPage: 1, total: 0, links: ['next' => 'https://api.default.test/v1/me/animelist?page=2']),
        'the next link disagrees with the last page',
    ],
    'an empty page without the total' => [
        fn () => Arr::except(AnicaFixtures::listResponse([], page: 1, lastPage: 1, total: 0), 'meta.total'),
        'could not be read',
    ],
]);

test('a failed final page cannot turn a populated list into an empty one', function () {
    fakeAnicaListPages([
        1 => AnicaFixtures::listResponse([AnicaFixtures::entryFor(1)], page: 1, lastPage: 2, total: 2),
        2 => AnicaFixtures::listResponse([], page: 2, lastPage: 2, total: 2),
    ]);

    expect(fn () => app(AnicaProvider::class)->fetchList(new ProviderCredentials('token')))
        ->toThrow(ProviderException::class, 'fewer entries arrived than the reported total');
});

test('a failure on a later page rejects the whole retrieval instead of returning the pages already read', function (Closure $failure, string $exception, string $message) {
    fakeAnicaListPages(array_replace(agreeingAnicaPages(), [2 => $failure()]));

    $thrown = null;

    try {
        app(AnicaProvider::class)->fetchList(new ProviderCredentials('token'));
    } catch (ProviderException $caught) {
        $thrown = $caught;
    }

    expect($thrown)->toBeInstanceOf($exception)
        ->and($thrown->getMessage())->toContain($message);
})->with([
    'a rejected token' => [fn () => Http::response([], 401), ReauthorizationRequiredException::class, 'Anica rejected the access token.'],
    'a missing scope' => [fn () => Http::response([], 403, ['WWW-Authenticate' => 'Bearer scope="account:read"']), ReauthorizationRequiredException::class, 'lacks the required scope (account:read)'],
    'an invalid request' => [fn () => Http::response(['errors' => []], 422), ProviderException::class, 'rejected the request as invalid (HTTP 422)'],
    'a server error' => [fn () => Http::response([], 500), ProviderException::class, 'Anica responded with HTTP 500.'],
    'a page that is not a success' => [fn () => Http::response(agreeingAnicaPages()[2], 206), ProviderException::class, 'Anica responded with HTTP 206.'],
    'an unreadable body' => [fn () => Http::response('<html>maintenance</html>'), ProviderException::class, 'could not be read'],
]);

test('a 429 on a later page is waited out and the retrieval still completes', function () {
    Sleep::fake();
    $attempts = 0;
    $pages = agreeingAnicaPages();
    Http::preventStrayRequests();
    Http::fake(['api.configured.test/v9/me/animelist*' => function (Request $request) use ($pages, &$attempts) {
        $page = (int) AnicaFixtures::query($request)['page'];

        if ($page === 2 && ++$attempts === 1) {
            return Http::response([], 429, ['Retry-After' => '2']);
        }

        return Http::response($pages[$page]);
    }]);

    $list = app(AnicaProvider::class)->fetchList(new ProviderCredentials('token'));

    expect($list)->toHaveCount(5);
    Sleep::assertSequence([Sleep::for(2)->seconds()]);
});

test('a 429 that persists on a later page cannot promote a partial list', function () {
    Sleep::fake();
    fakeAnicaListPages(array_replace(agreeingAnicaPages(), [2 => Http::response([], 429, ['Retry-After' => '1'])]));

    expect(fn () => app(AnicaProvider::class)->fetchList(new ProviderCredentials('token')))
        ->toThrow(ProviderException::class, 'Anica is rate limiting requests. Try again later.');
});
