<?php

use App\Integrations\Anica\AnicaAuthentication;
use App\Integrations\Anica\AnicaProvider;
use App\Integrations\Contracts\DeviceOAuthProvider;
use App\Integrations\Contracts\RenewsCredentials;
use App\Integrations\Data\DeviceAuthorizationGrant;
use App\Integrations\Data\ProviderCredentials;
use App\Integrations\Enums\AuthenticationType;
use App\Integrations\Enums\DevicePollOutcome;
use App\Integrations\Exceptions\ProviderException;
use App\Integrations\Exceptions\ReauthorizationRequiredException;
use App\Integrations\ProviderRegistry;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ConnectTimeoutException;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Psr7\Request as GuzzleRequest;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\AnicaFixtures;

beforeEach(function () {
    config()->set('integrations.anica.issuer_url', 'https://issuer.configured.test');
});

test('requests a device code for the full set of scopes with the pinned client and no secret', function () {
    Http::preventStrayRequests();
    Http::fake(['issuer.configured.test/oauth2/device/code' => Http::response(AnicaFixtures::deviceCode())]);

    app(AnicaAuthentication::class)->requestDeviceAuthorization();

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && $request->url() === 'https://issuer.configured.test/oauth2/device/code'
        && $request->isForm()
        && $request->data() === ['client_id' => '1e74e468-586c-4634-af6a-5aaf2d85c825', 'scope' => 'public:read account:read anicpy:status']);
});

test('reads the device code, user code, verification details, expiry and interval from the response', function () {
    Http::preventStrayRequests();
    Http::fake(['issuer.configured.test/oauth2/device/code' => Http::response(AnicaFixtures::deviceCode())]);

    $grant = app(AnicaAuthentication::class)->requestDeviceAuthorization();

    expect($grant)->toBeInstanceOf(DeviceAuthorizationGrant::class)
        ->and($grant->deviceCode)->toBe('device-code-secret')
        ->and($grant->userCode)->toBe('ABCD-1234')
        ->and($grant->verificationUri)->toBe('https://issuer.configured.test/oauth2/device')
        ->and($grant->verificationUriComplete)->toBe('https://issuer.configured.test/oauth2/device?user_code=ABCD-1234')
        ->and($grant->expiresIn)->toBe(600)
        ->and($grant->interval)->toBe(5);
});

test('uses the expiry and interval Anica returns instead of assuming 600 and 5 seconds', function () {
    Http::preventStrayRequests();
    Http::fake(['issuer.configured.test/oauth2/device/code' => Http::response(AnicaFixtures::deviceCode([
        'expires_in' => 900,
        'interval' => 10,
        'verification_uri_complete' => null,
    ]))]);

    $grant = app(AnicaAuthentication::class)->requestDeviceAuthorization();

    expect($grant->expiresIn)->toBe(900)
        ->and($grant->interval)->toBe(10)
        ->and($grant->verificationUriComplete)->toBeNull();
});

test('surfaces the OAuth error code when Anica refuses the request, without the response body', function (int $status, array $body, string $message) {
    Http::preventStrayRequests();
    Http::fake(['issuer.configured.test/oauth2/device/code' => Http::response($body, $status)]);

    expect(fn () => app(AnicaAuthentication::class)->requestDeviceAuthorization())
        ->toThrow(ProviderException::class, $message);
})->with([
    'invalid scope' => [400, ['error' => 'invalid_scope', 'error_description' => 'The scope is not allowed.'], 'Anica refused the device authorization request (invalid_scope).'],
    'invalid target' => [400, ['error' => 'invalid_target'], 'Anica refused the device authorization request (invalid_target).'],
    'error text that is not a code' => [400, ['error' => 'Something <b>broke</b> with token abc'], 'Anica refused the device authorization request (HTTP 400).'],
    'server error without a body' => [503, [], 'Anica refused the device authorization request (HTTP 503).'],
]);

test('fails with a sanitized error when Anica cannot be reached', function () {
    Http::preventStrayRequests();
    Http::fake(['issuer.configured.test/oauth2/device/code' => Http::failedConnection()]);

    expect(fn () => app(AnicaAuthentication::class)->requestDeviceAuthorization())
        ->toThrow(ProviderException::class, 'Anica could not be reached.');
});

test('rejects a device authorization that is missing what pairing needs', function (array $overrides) {
    Http::preventStrayRequests();
    Http::fake(['issuer.configured.test/oauth2/device/code' => Http::response(AnicaFixtures::deviceCode($overrides))]);

    expect(fn () => app(AnicaAuthentication::class)->requestDeviceAuthorization())
        ->toThrow(ProviderException::class, 'Anica returned an incomplete device authorization.');
})->with([
    'no device code' => [['device_code' => null]],
    'blank user code' => [['user_code' => ' ']],
    'no verification URI' => [['verification_uri' => null]],
    'text expiry' => [['expires_in' => '600']],
    'zero expiry' => [['expires_in' => 0]],
    'no interval' => [['interval' => null]],
    'zero interval' => [['interval' => 0]],
]);

test('registers Anica as a Device OAuth provider in the registry', function () {
    $registry = app(ProviderRegistry::class);

    expect($registry->has('anica'))->toBeTrue()
        ->and($registry->authentication('anica'))->toBeInstanceOf(DeviceOAuthProvider::class)
        ->and($registry->authentication('anica'))->toBeInstanceOf(AnicaAuthentication::class)
        ->and($registry->authentication('anica'))->toBeInstanceOf(RenewsCredentials::class)
        ->and($registry->authenticationType('anica'))->toBe(AuthenticationType::DeviceOAuth)
        ->and($registry->retrieval('anica'))->toBeInstanceOf(AnicaProvider::class);
});

test('polls the token endpoint with the device code grant, the pinned client and no secret', function () {
    Http::preventStrayRequests();
    Http::fake(['issuer.configured.test/oauth2/token' => Http::response(['error' => 'authorization_pending'], 400)]);

    app(AnicaAuthentication::class)->pollDeviceAuthorization('device-code-secret');

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && $request->url() === 'https://issuer.configured.test/oauth2/token'
        && $request->isForm()
        && $request->data() === [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:device_code',
            'client_id' => '1e74e468-586c-4634-af6a-5aaf2d85c825',
            'device_code' => 'device-code-secret',
        ]);
});

test('maps each poll answer to its outcome', function (int $status, string $error, DevicePollOutcome $expected) {
    Http::preventStrayRequests();
    Http::fake(['issuer.configured.test/oauth2/token' => Http::response(['error' => $error], $status)]);

    $result = app(AnicaAuthentication::class)->pollDeviceAuthorization('device-code');

    expect($result->outcome)->toBe($expected)
        ->and($result->credentials)->toBeNull();
})->with([
    'pending' => [400, 'authorization_pending', DevicePollOutcome::Pending],
    'slow down' => [400, 'slow_down', DevicePollOutcome::SlowDown],
    'denied' => [401, 'access_denied', DevicePollOutcome::Denied],
    'expired token' => [400, 'expired_token', DevicePollOutcome::Expired],
    'invalid grant' => [400, 'invalid_grant', DevicePollOutcome::Expired],
]);

test('an approval yields the token pair with an expiry counted from the response', function () {
    $this->freezeSecond();
    Http::preventStrayRequests();
    Http::fake(['issuer.configured.test/oauth2/token' => Http::response(AnicaFixtures::tokens())]);

    $result = app(AnicaAuthentication::class)->pollDeviceAuthorization('device-code');

    expect($result->outcome)->toBe(DevicePollOutcome::Approved)
        ->and($result->credentials->token)->toBe('access-token-1')
        ->and($result->credentials->refreshToken)->toBe('refresh-token-1')
        ->and($result->credentials->expiresAt->equalTo(now()->addDays(7)))->toBeTrue()
        ->and($result->credentials->scopes)->toBe(['public:read', 'account:read', 'anicpy:status']);
});

test('records the scopes Anica reports when its token response lists them', function () {
    Http::preventStrayRequests();
    Http::fake(['issuer.configured.test/oauth2/token' => Http::response(AnicaFixtures::tokens(['scope' => 'account:read  public:read']))]);

    $result = app(AnicaAuthentication::class)->pollDeviceAuthorization('device-code');

    expect($result->credentials->scopes)->toBe(['account:read', 'public:read']);
});

test('renewing an account authorized before anicpy:status was asked for does not claim it', function (?array $granted) {
    Http::preventStrayRequests();
    Http::fake(['issuer.configured.test/oauth2/token' => Http::response(AnicaFixtures::tokens())]);
    $current = new ProviderCredentials('old-access', 'old-refresh', now()->subMinute(), $granted);

    $renewed = app(AnicaAuthentication::class)->renew($current);

    expect($renewed->scopes)->toBe($granted ?? ['account:read']);
})->with([
    'scopes that were recorded' => [['account:read']],
    'scopes that were never recorded' => [null],
]);

test('accepts the Bearer token type in any letter case', function () {
    Http::preventStrayRequests();
    Http::fake(['issuer.configured.test/oauth2/token' => Http::response(AnicaFixtures::tokens(['token_type' => 'bearer']))]);

    $result = app(AnicaAuthentication::class)->pollDeviceAuthorization('device-code');

    expect($result->outcome)->toBe(DevicePollOutcome::Approved);
});

test('rejects an approval that is not a complete Bearer token pair', function (array $overrides) {
    Http::preventStrayRequests();
    Http::fake(['issuer.configured.test/oauth2/token' => Http::response(AnicaFixtures::tokens($overrides))]);

    expect(fn () => app(AnicaAuthentication::class)->pollDeviceAuthorization('device-code'))
        ->toThrow(ProviderException::class, 'Anica returned an incomplete token response.');
})->with([
    'no access token' => [['access_token' => null]],
    'blank refresh token' => [['refresh_token' => '']],
    'no refresh token' => [['refresh_token' => null]],
    'other token type' => [['token_type' => 'MAC']],
    'no token type' => [['token_type' => null]],
    'text lifetime' => [['expires_in' => '604800']],
    'zero lifetime' => [['expires_in' => 0]],
]);

test('anything else leaves the session alone and reports a sanitized error', function (int $status, array $body, string $message) {
    Http::preventStrayRequests();
    Http::fake(['issuer.configured.test/oauth2/token' => Http::response($body, $status)]);

    expect(fn () => app(AnicaAuthentication::class)->pollDeviceAuthorization('device-code-secret'))
        ->toThrow(ProviderException::class, $message);
})->with([
    'unknown OAuth error' => [400, ['error' => 'invalid_client'], 'Anica could not complete the pairing check (invalid_client).'],
    'pending reported as a server error' => [500, ['error' => 'authorization_pending'], 'Anica could not complete the pairing check (authorization_pending).'],
    'server error without a body' => [503, [], 'Anica could not complete the pairing check (HTTP 503).'],
    'denial with a status Anica does not use' => [403, ['error' => 'access_denied'], 'Anica could not complete the pairing check (access_denied).'],
]);

test('fails with a sanitized error when Anica cannot be reached while polling', function () {
    Http::preventStrayRequests();
    Http::fake(['issuer.configured.test/oauth2/token' => Http::failedConnection()]);

    expect(fn () => app(AnicaAuthentication::class)->pollDeviceAuthorization('device-code-secret'))
        ->toThrow(ProviderException::class, 'Anica could not be reached.');
});

test('renews with the refresh token grant, the pinned client and no secret', function () {
    Http::preventStrayRequests();
    Http::fake(['issuer.configured.test/oauth2/token' => Http::response(AnicaFixtures::tokens())]);

    app(AnicaAuthentication::class)->renew(new ProviderCredentials('old-access', 'old-refresh'));

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && $request->url() === 'https://issuer.configured.test/oauth2/token'
        && $request->isForm()
        && $request->data() === [
            'grant_type' => 'refresh_token',
            'client_id' => '1e74e468-586c-4634-af6a-5aaf2d85c825',
            'refresh_token' => 'old-refresh',
        ]);
});

test('a renewal replaces both tokens and counts the new expiry from the response', function () {
    $this->freezeSecond();
    Http::preventStrayRequests();
    Http::fake(['issuer.configured.test/oauth2/token' => Http::response(AnicaFixtures::tokens([
        'access_token' => 'new-access',
        'refresh_token' => 'new-refresh',
        'expires_in' => 3600,
    ]))]);
    $current = new ProviderCredentials('old-access', 'old-refresh', now()->subMinute(), ['account:read', 'public:read'], ['note' => 'kept']);

    $renewed = app(AnicaAuthentication::class)->renew($current);

    expect($renewed->token)->toBe('new-access')
        ->and($renewed->refreshToken)->toBe('new-refresh')
        ->and($renewed->expiresAt->equalTo(now()->addHour()))->toBeTrue()
        ->and($renewed->scopes)->toBe(['account:read', 'public:read'])
        ->and($renewed->metadata)->toBe(['note' => 'kept']);
});

test('a renewal Anica does not complete leaves the credentials untouched', function () {
    Http::preventStrayRequests();
    Http::fake(['issuer.configured.test/oauth2/token' => Http::response(['error' => 'temporarily_unavailable'], 503)]);

    expect(fn () => app(AnicaAuthentication::class)->renew(new ProviderCredentials('old-access', 'old-refresh')))
        ->toThrow(ProviderException::class, 'Anica could not renew the credentials (temporarily_unavailable).');
});

test('a rejected refresh token requires a fresh device authorization', function (int $status) {
    Http::preventStrayRequests();
    Http::fake(['issuer.configured.test/oauth2/token' => Http::response(['error' => 'invalid_grant'], $status)]);

    expect(fn () => app(AnicaAuthentication::class)->renew(new ProviderCredentials('old-access', 'old-refresh')))
        ->toThrow(ReauthorizationRequiredException::class, 'Anica rejected the refresh token.');
})->with([400, 401]);

test('a success that cannot be read as a token pair requires a fresh device authorization', function (Closure $response) {
    Http::preventStrayRequests();
    Http::fake(['issuer.configured.test/oauth2/token' => $response()]);

    expect(fn () => app(AnicaAuthentication::class)->renew(new ProviderCredentials('old-access', 'old-refresh')))
        ->toThrow(ReauthorizationRequiredException::class, 'could not be read');
})->with([
    'no new refresh token' => [fn () => Http::response(AnicaFixtures::tokens(['refresh_token' => null]))],
    'no access token' => [fn () => Http::response(AnicaFixtures::tokens(['access_token' => '']))],
    'not JSON' => [fn () => Http::response('<html>gateway</html>', 200)],
]);

test('a connection that fails while the renewal is in flight requires a fresh device authorization', function (?Closure $cause) {
    Http::preventStrayRequests();
    Http::fake(['issuer.configured.test/oauth2/token' => fn () => throw new ConnectionException('Connection failed', 0, $cause === null ? null : $cause())]);

    expect(fn () => app(AnicaAuthentication::class)->renew(new ProviderCredentials('old-access', 'old-refresh')))
        ->toThrow(ReauthorizationRequiredException::class, 'unknown whether Anica replaced them');
})->with([
    'timed out waiting for the response' => [fn () => new NetworkTimeoutException('timed out', new GuzzleRequest('POST', 'https://issuer.configured.test/oauth2/token'))],
    'dropped after connecting' => [fn () => new NetworkException('reset', new GuzzleRequest('POST', 'https://issuer.configured.test/oauth2/token'))],
    'no details about the failure' => [null],
]);

test('a failure that cannot have reached Anica leaves the credentials usable', function (Closure $cause) {
    Http::preventStrayRequests();
    Http::fake(['issuer.configured.test/oauth2/token' => fn () => throw new ConnectionException('Connection failed', 0, $cause())]);
    $thrown = null;

    try {
        app(AnicaAuthentication::class)->renew(new ProviderCredentials('old-access', 'old-refresh'));
    } catch (ProviderException $exception) {
        $thrown = $exception;
    }

    expect($thrown)->toBeInstanceOf(ProviderException::class)
        ->not->toBeInstanceOf(ReauthorizationRequiredException::class)
        ->and($thrown->getMessage())->toBe('Anica could not be reached.');
})->with([
    'connection refused' => [fn () => new ConnectException('refused', new GuzzleRequest('POST', 'https://issuer.configured.test/oauth2/token'))],
    'connecting timed out' => [fn () => new ConnectTimeoutException('timed out', new GuzzleRequest('POST', 'https://issuer.configured.test/oauth2/token'))],
]);
