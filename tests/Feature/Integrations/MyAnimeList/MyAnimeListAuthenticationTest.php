<?php

use App\Integrations\Contracts\AuthorizationCodeProvider;
use App\Integrations\Contracts\RenewsCredentials;
use App\Integrations\Data\ProviderCredentials;
use App\Integrations\Enums\AuthenticationType;
use App\Integrations\Exceptions\ProviderException;
use App\Integrations\Exceptions\ReauthorizationRequiredException;
use App\Integrations\MyAnimeList\MyAnimeListAuthentication;
use App\Integrations\MyAnimeList\MyAnimeListProvider;
use App\Integrations\ProviderRegistry;
use App\Models\ProviderConfiguration;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ConnectTimeoutException;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Psr7\Request as GuzzleRequest;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\ApplicationKey;
use Tests\Support\MyAnimeListFixtures;

beforeEach(function () {
    ProviderConfiguration::factory()->oauthApp()->create();
});

/**
 * Get the query parameters of the authorization address.
 *
 * @return array<string, string>
 */
function authorizationQuery(string $url): array
{
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    return $query;
}

test('registers MyAnimeList as an authorization code provider that renews its credentials', function () {
    $registry = app(ProviderRegistry::class);

    expect($registry->has('mal'))->toBeTrue()
        ->and($registry->authentication('mal'))->toBeInstanceOf(AuthorizationCodeProvider::class)
        ->and($registry->authentication('mal'))->toBeInstanceOf(MyAnimeListAuthentication::class)
        ->and($registry->authentication('mal'))->toBeInstanceOf(RenewsCredentials::class)
        ->and($registry->authenticationType('mal'))->toBe(AuthenticationType::AuthorizationCode)
        ->and($registry->retrieval('mal'))->toBeInstanceOf(MyAnimeListProvider::class);
});

test('sends the administrator to MyAnimeList with plain PKCE, where the challenge is the verifier itself', function () {
    $url = app(MyAnimeListAuthentication::class)->authorizationUrl('state-1', 'verifier-1');

    expect(explode('?', $url)[0])->toBe('https://myanimelist.net/v1/oauth2/authorize')
        ->and(authorizationQuery($url))->toBe([
            'response_type' => 'code',
            'client_id' => 'client-id-1',
            'state' => 'state-1',
            'redirect_uri' => 'https://anicpy.test/oauth/mal/callback',
            'code_challenge' => 'verifier-1',
            'code_challenge_method' => 'plain',
        ]);
});

test('asks for no scope, because a backup only reads', function () {
    $url = app(MyAnimeListAuthentication::class)->authorizationUrl('state-1', 'verifier-1');

    expect(authorizationQuery($url))->not->toHaveKey('scope');
});

test('uses the client and the redirect address the administrator saved, as they are saved now', function () {
    ProviderConfiguration::query()->update(['client_id' => 'other-client', 'callback_url' => 'https://backup.example.org/oauth/mal/callback']);

    $query = authorizationQuery(app(MyAnimeListAuthentication::class)->authorizationUrl('state-1', 'verifier-1'));

    expect($query['client_id'])->toBe('other-client')
        ->and($query['redirect_uri'])->toBe('https://backup.example.org/oauth/mal/callback');
});

test('refuses to authorize, exchange a code or renew credentials while the app is not set up', function (Closure $breakApp) {
    $breakApp();
    Http::preventStrayRequests();
    $authentication = app(MyAnimeListAuthentication::class);
    $message = 'The MyAnimeList app is not set up: enter its details on the Connections page.';

    expect(fn () => $authentication->authorizationUrl('state-1', 'verifier-1'))->toThrow(ProviderException::class, $message)
        ->and(fn () => $authentication->exchangeCode('code-1', 'verifier-1'))->toThrow(ProviderException::class, $message)
        ->and(fn () => $authentication->renew(new ProviderCredentials('old-access', 'old-refresh')))->toThrow(ProviderException::class, $message);
    Http::assertNothingSent();
})->with([
    'no app saved' => [fn () => ProviderConfiguration::query()->delete()],
    'no client ID' => [fn () => ProviderConfiguration::query()->update(['client_id' => null])],
    'no redirect address' => [fn () => ProviderConfiguration::query()->update(['callback_url' => null])],
    'a client secret that cannot be read any more' => [fn () => ApplicationKey::lose()],
]);

test('a public app, which has no client secret, authorizes, exchanges a code and renews without one', function () {
    ProviderConfiguration::query()->update(['client_secret' => null]);
    Http::preventStrayRequests();
    Http::fake(['myanimelist.net/v1/oauth2/token' => Http::response(MyAnimeListFixtures::tokens())]);
    $authentication = app(MyAnimeListAuthentication::class);

    $url = $authentication->authorizationUrl('state-1', 'verifier-1');
    $authentication->exchangeCode('code-1', 'verifier-1');
    $authentication->renew(new ProviderCredentials('old-access', 'old-refresh'));

    expect(authorizationQuery($url)['client_id'])->toBe('client-id-1');
    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request) => $request->data() === [
        'client_id' => 'client-id-1',
        'grant_type' => 'authorization_code',
        'code' => 'code-1',
        'code_verifier' => 'verifier-1',
        'redirect_uri' => 'https://anicpy.test/oauth/mal/callback',
    ]);
    Http::assertSent(fn (Request $request) => $request->data() === [
        'client_id' => 'client-id-1',
        'grant_type' => 'refresh_token',
        'refresh_token' => 'old-refresh',
    ]);
});

test('exchanges the code with the client secret, the verifier and the same redirect address', function () {
    Http::preventStrayRequests();
    Http::fake(['myanimelist.net/v1/oauth2/token' => Http::response(MyAnimeListFixtures::tokens())]);

    app(MyAnimeListAuthentication::class)->exchangeCode('code-1', 'verifier-1');

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && $request->url() === 'https://myanimelist.net/v1/oauth2/token'
        && $request->isForm()
        && $request->data() === [
            'client_id' => 'client-id-1',
            'client_secret' => 'client-secret-1',
            'grant_type' => 'authorization_code',
            'code' => 'code-1',
            'code_verifier' => 'verifier-1',
            'redirect_uri' => 'https://anicpy.test/oauth/mal/callback',
        ]);
});

test('an exchanged code yields the token pair with an expiry counted from the response and no scopes', function () {
    $this->freezeSecond();
    Http::preventStrayRequests();
    Http::fake(['myanimelist.net/v1/oauth2/token' => Http::response(MyAnimeListFixtures::tokens())]);

    $credentials = app(MyAnimeListAuthentication::class)->exchangeCode('code-1', 'verifier-1');

    expect($credentials->token)->toBe('access-token-1')
        ->and($credentials->refreshToken)->toBe('refresh-token-1')
        ->and($credentials->expiresAt->equalTo(now()->addSeconds(2678400)))->toBeTrue()
        ->and($credentials->scopes)->toBeNull();
});

test('surfaces only the OAuth error code when MyAnimeList refuses the code', function (int $status, array $body, string $message) {
    Http::preventStrayRequests();
    Http::fake(['myanimelist.net/v1/oauth2/token' => Http::response($body, $status)]);

    expect(fn () => app(MyAnimeListAuthentication::class)->exchangeCode('code-1', 'verifier-1'))
        ->toThrow(ProviderException::class, $message);
})->with([
    'invalid grant' => [400, ['error' => 'invalid_grant', 'message' => 'The code was already used.'], 'MyAnimeList refused the authorization code (invalid_grant).'],
    'error text that is not a code' => [400, ['error' => 'Something <b>broke</b> with code abc'], 'MyAnimeList refused the authorization code (HTTP 400).'],
    'server error without a body' => [503, [], 'MyAnimeList refused the authorization code (HTTP 503).'],
]);

test('fails with a sanitized error when MyAnimeList cannot be reached for the exchange', function () {
    Http::preventStrayRequests();
    Http::fake(['myanimelist.net/v1/oauth2/token' => Http::failedConnection()]);

    expect(fn () => app(MyAnimeListAuthentication::class)->exchangeCode('code-1', 'verifier-1'))
        ->toThrow(ProviderException::class, 'MyAnimeList could not be reached.');
});

test('rejects a token response that is not a complete Bearer token pair', function (array $overrides) {
    Http::preventStrayRequests();
    Http::fake(['myanimelist.net/v1/oauth2/token' => Http::response(MyAnimeListFixtures::tokens($overrides))]);

    expect(fn () => app(MyAnimeListAuthentication::class)->exchangeCode('code-1', 'verifier-1'))
        ->toThrow(ProviderException::class, 'MyAnimeList returned an incomplete token response.');
})->with([
    'no access token' => [['access_token' => null]],
    'no refresh token' => [['refresh_token' => null]],
    'a token type that is not Bearer' => [['token_type' => 'MAC']],
    'text expiry' => [['expires_in' => '2678400']],
    'zero expiry' => [['expires_in' => 0]],
]);

test('renews with the refresh grant, the client secret and the refresh token, and returns the new pair', function () {
    $this->freezeSecond();
    Http::preventStrayRequests();
    Http::fake(['myanimelist.net/v1/oauth2/token' => Http::response(MyAnimeListFixtures::tokens(['access_token' => 'access-token-2', 'refresh_token' => 'refresh-token-2']))]);

    $renewed = app(MyAnimeListAuthentication::class)->renew(new ProviderCredentials('old-access', 'old-refresh', now()->subMinute()->toImmutable()));

    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && $request->url() === 'https://myanimelist.net/v1/oauth2/token'
        && $request->isForm()
        && $request->data() === [
            'client_id' => 'client-id-1',
            'client_secret' => 'client-secret-1',
            'grant_type' => 'refresh_token',
            'refresh_token' => 'old-refresh',
        ]);
    expect($renewed->token)->toBe('access-token-2')
        ->and($renewed->refreshToken)->toBe('refresh-token-2')
        ->and($renewed->expiresAt->equalTo(now()->addSeconds(2678400)))->toBeTrue();
});

test('a rejected refresh token requires a fresh authorization', function (int $status) {
    Http::preventStrayRequests();
    Http::fake(['myanimelist.net/v1/oauth2/token' => Http::response(['error' => 'invalid_grant'], $status)]);

    expect(fn () => app(MyAnimeListAuthentication::class)->renew(new ProviderCredentials('old-access', 'old-refresh')))
        ->toThrow(ReauthorizationRequiredException::class, 'MyAnimeList rejected the refresh token.');
})->with([
    'answered 400' => [400],
    'answered 401' => [401],
]);

test('an error that does not judge the refresh token leaves the credentials usable', function (int $status, array $body) {
    Http::preventStrayRequests();
    Http::fake(['myanimelist.net/v1/oauth2/token' => Http::response($body, $status)]);
    $thrown = null;

    try {
        app(MyAnimeListAuthentication::class)->renew(new ProviderCredentials('old-access', 'old-refresh'));
    } catch (ProviderException $exception) {
        $thrown = $exception;
    }

    expect($thrown)->toBeInstanceOf(ProviderException::class)
        ->not->toBeInstanceOf(ReauthorizationRequiredException::class)
        ->and($thrown->getMessage())->toStartWith('MyAnimeList could not renew the credentials (');
})->with([
    'a client MyAnimeList does not accept, which would hit every account' => [401, ['error' => 'invalid_client']],
    'a server error' => [503, []],
]);

test('a success that cannot be read as a token pair requires a fresh authorization, since the old token may be consumed', function () {
    Http::preventStrayRequests();
    Http::fake(['myanimelist.net/v1/oauth2/token' => Http::response(MyAnimeListFixtures::tokens(['refresh_token' => null]))]);

    expect(fn () => app(MyAnimeListAuthentication::class)->renew(new ProviderCredentials('old-access', 'old-refresh')))
        ->toThrow(ReauthorizationRequiredException::class, 'unknown whether it replaced the credentials');
});

test('a connection that fails while the renewal is in flight requires a fresh authorization', function (?Closure $cause) {
    Http::preventStrayRequests();
    Http::fake(['myanimelist.net/v1/oauth2/token' => fn () => throw new ConnectionException('Connection failed', 0, $cause === null ? null : $cause())]);

    expect(fn () => app(MyAnimeListAuthentication::class)->renew(new ProviderCredentials('old-access', 'old-refresh')))
        ->toThrow(ReauthorizationRequiredException::class, 'unknown whether MyAnimeList replaced them');
})->with([
    'timed out waiting for the response' => [fn () => new NetworkTimeoutException('timed out', new GuzzleRequest('POST', 'https://myanimelist.net/v1/oauth2/token'))],
    'dropped after connecting' => [fn () => new NetworkException('reset', new GuzzleRequest('POST', 'https://myanimelist.net/v1/oauth2/token'))],
    'no details about the failure' => [null],
]);

test('a failure that cannot have reached MyAnimeList leaves the credentials usable', function (Closure $cause) {
    Http::preventStrayRequests();
    Http::fake(['myanimelist.net/v1/oauth2/token' => fn () => throw new ConnectionException('Connection failed', 0, $cause())]);
    $thrown = null;

    try {
        app(MyAnimeListAuthentication::class)->renew(new ProviderCredentials('old-access', 'old-refresh'));
    } catch (ProviderException $exception) {
        $thrown = $exception;
    }

    expect($thrown)->toBeInstanceOf(ProviderException::class)
        ->not->toBeInstanceOf(ReauthorizationRequiredException::class)
        ->and($thrown->getMessage())->toBe('MyAnimeList could not be reached.');
})->with([
    'connection refused' => [fn () => new ConnectException('refused', new GuzzleRequest('POST', 'https://myanimelist.net/v1/oauth2/token'))],
    'connecting timed out' => [fn () => new ConnectTimeoutException('timed out', new GuzzleRequest('POST', 'https://myanimelist.net/v1/oauth2/token'))],
]);
