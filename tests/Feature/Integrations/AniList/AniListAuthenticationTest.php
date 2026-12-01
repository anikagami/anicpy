<?php

use App\Integrations\AniList\AniListAuthentication;
use App\Integrations\AniList\AniListProvider;
use App\Integrations\Contracts\AuthorizationCodeProvider;
use App\Integrations\Contracts\RenewsCredentials;
use App\Integrations\Exceptions\ProviderException;
use App\Integrations\ProviderRegistry;
use App\Models\ProviderConfiguration;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\AniListFixtures;

beforeEach(function () {
    ProviderConfiguration::factory()->oauthApp('anilist')->create();
});

test('registers AniList as an authorization code provider that cannot renew its credentials', function () {
    $registry = app(ProviderRegistry::class);

    expect($registry->authentication('anilist'))->toBeInstanceOf(AniListAuthentication::class)
        ->toBeInstanceOf(AuthorizationCodeProvider::class)
        ->not->toBeInstanceOf(RenewsCredentials::class)
        ->and($registry->retrieval('anilist'))->toBeInstanceOf(AniListProvider::class);
});

test('sends the administrator to AniList with the client, the redirect address and the state, and nothing else', function () {
    $url = app(AniListAuthentication::class)->authorizationUrl('state-1', 'verifier-1');
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    expect(explode('?', $url)[0])->toBe('https://anilist.co/api/v2/oauth/authorize')
        ->and($query)->toBe([
            'client_id' => 'client-id-1',
            'redirect_uri' => 'https://anicpy.test/oauth/anilist/callback',
            'response_type' => 'code',
            'state' => 'state-1',
        ]);
});

test('exchanges the code as JSON and keeps a token that expires in a year, without the refresh token', function () {
    Http::preventStrayRequests();
    Http::fake(['anilist.co/api/v2/oauth/token' => Http::response(AniListFixtures::tokens())]);

    $credentials = app(AniListAuthentication::class)->exchangeCode('code-1', 'verifier-1');

    Http::assertSent(fn (Request $request) => $request->isJson()
        && $request->data() === [
            'grant_type' => 'authorization_code',
            'client_id' => 'client-id-1',
            'client_secret' => 'client-secret-1',
            'redirect_uri' => 'https://anicpy.test/oauth/anilist/callback',
            'code' => 'code-1',
        ]);
    expect($credentials->token)->toBe('access-token-1')
        ->and($credentials->refreshToken)->toBeNull()
        ->and($credentials->expiresAt->diffInDays(now(), true))->toBeGreaterThan(364);
});

test('reports a refused or incomplete exchange without anything from the response', function (array $body, int $status, string $message) {
    Http::preventStrayRequests();
    Http::fake(['anilist.co/api/v2/oauth/token' => Http::response($body, $status)]);

    expect(fn () => app(AniListAuthentication::class)->exchangeCode('code-1', 'verifier-1'))
        ->toThrow(ProviderException::class, $message);
})->with([
    'a refused code' => [['error' => 'invalid_grant', 'error_description' => 'secret detail', 'hint' => 'client-secret-1'], 400, 'AniList refused the authorization code (invalid_grant).'],
    'an unreadable error' => [['error' => 'Not A Code!'], 500, 'AniList refused the authorization code (HTTP 500).'],
    'no expiry' => [['token_type' => 'Bearer', 'access_token' => 'token'], 200, 'AniList returned an incomplete token response.'],
    'a blank token' => [['token_type' => 'Bearer', 'access_token' => ' ', 'expires_in' => 1000], 200, 'AniList returned an incomplete token response.'],
]);

test('a client without a readable secret is not set up, and nothing is sent', function () {
    Http::preventStrayRequests();
    ProviderConfiguration::query()->where('provider', 'anilist')->update(['client_secret' => null]);

    expect(fn () => app(AniListAuthentication::class)->authorizationUrl('state-1', 'verifier-1'))
        ->toThrow(ProviderException::class, 'The AniList client is not set up')
        ->and(fn () => app(AniListAuthentication::class)->exchangeCode('code-1', 'verifier-1'))
        ->toThrow(ProviderException::class, 'The AniList client is not set up');
    Http::assertNothingSent();
});
