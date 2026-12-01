<?php

use App\Enums\ConnectionStatus;
use App\Integrations\Enums\AuthenticationType;
use App\Integrations\Exceptions\ProviderException;
use App\Integrations\Exceptions\ReauthorizationRequiredException;
use App\Integrations\ProviderRegistry;
use App\Integrations\StoredCredentialSupplier;
use App\Models\Connection;
use App\Models\Credential;
use App\Models\ProviderConfiguration;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Psr7\Request as GuzzleRequest;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Support\AnicaFixtures;
use Tests\Support\FakeAnimeProvider;
use Tests\Support\FakePersonalAccessTokenAuthentication;
use Tests\Support\MyAnimeListFixtures;

beforeEach(function () {
    config()->set('integrations.anica.issuer_url', 'https://issuer.configured.test');
});

/**
 * Create an Anica connection with credentials that expire after the given number of seconds.
 */
function anicaConnectionExpiringIn(int $seconds, string $token = 'access-token-1', string $refreshToken = 'refresh-token-1'): Connection
{
    $connection = Connection::factory()->create(['provider' => 'anica']);
    Credential::factory()->for($connection)->create([
        'token' => $token,
        'refresh_token' => $refreshToken,
        'expires_at' => now()->addSeconds($seconds),
    ]);

    return $connection;
}

function fakeAnicaRenewal(array $tokens = []): void
{
    Http::preventStrayRequests();
    Http::fake(['issuer.configured.test/oauth2/token' => Http::response(AnicaFixtures::tokens([
        'access_token' => 'access-token-2',
        'refresh_token' => 'refresh-token-2',
    ] + $tokens))]);
}

test('supplies stored credentials without contacting the provider while they are not about to expire', function () {
    $this->freezeSecond();
    Http::preventStrayRequests();
    $connection = anicaConnectionExpiringIn(86400);

    $credentials = app(StoredCredentialSupplier::class)->usableCredentials($connection);

    expect($credentials->token)->toBe('access-token-1')
        ->and($credentials->refreshToken)->toBe('refresh-token-1');
    Http::assertNothingSent();
});

test('supplies credentials saved before a restart without asking Anica again', function () {
    $this->freezeSecond();
    $connectionId = anicaConnectionExpiringIn(86400, 'token-from-before-restart', 'refresh-from-before-restart')->id;
    $database = DB::connection()->getPdo();

    $this->refreshApplication();
    DB::connection()->setPdo($database)->setReadPdo($database);
    Http::preventStrayRequests();
    $credentials = app(StoredCredentialSupplier::class)->usableCredentials(Connection::query()->findOrFail($connectionId));

    expect($credentials->token)->toBe('token-from-before-restart')
        ->and($credentials->refreshToken)->toBe('refresh-from-before-restart');
    Http::assertNothingSent();
});

test('renews credentials that expire within five minutes and uses the new pair', function (int $secondsLeft, bool $renewed) {
    $this->freezeSecond();
    fakeAnicaRenewal();
    $connection = anicaConnectionExpiringIn($secondsLeft);

    $credentials = app(StoredCredentialSupplier::class)->usableCredentials($connection);

    expect($credentials->token)->toBe($renewed ? 'access-token-2' : 'access-token-1');
    $renewed ? Http::assertSentCount(1) : Http::assertNothingSent();
})->with([
    'already expired' => [-60, true],
    'five minutes left' => [300, true],
    'just over five minutes left' => [301, false],
]);

test('sends the stored refresh token with the pinned client and no secret', function () {
    $this->freezeSecond();
    fakeAnicaRenewal();
    $connection = anicaConnectionExpiringIn(60, refreshToken: 'the-stored-refresh-token');

    app(StoredCredentialSupplier::class)->usableCredentials($connection);

    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && $request->url() === 'https://issuer.configured.test/oauth2/token'
        && $request->isForm()
        && $request->data() === [
            'grant_type' => 'refresh_token',
            'client_id' => '1e74e468-586c-4634-af6a-5aaf2d85c825',
            'refresh_token' => 'the-stored-refresh-token',
        ]);
});

test('stores the new token pair and its expiry, encrypted, before returning it', function () {
    $this->freezeSecond();
    fakeAnicaRenewal();
    $connection = anicaConnectionExpiringIn(60);

    app(StoredCredentialSupplier::class)->usableCredentials($connection);

    $stored = Credential::query()->where('connection_id', $connection->id)->sole();
    expect($stored->token)->toBe('access-token-2')
        ->and($stored->refresh_token)->toBe('refresh-token-2')
        ->and($stored->expires_at->equalTo(now()->addDays(7)))->toBeTrue()
        ->and($stored->scopes)->toBe(['account:read']);
    expect(DB::table('credentials')->value('token'))->not->toContain('access-token-2')
        ->and(DB::table('credentials')->value('refresh_token'))->not->toContain('refresh-token-2');
});

test('a caller that waited for another renewal uses the rotated credentials instead of renewing again', function () {
    $this->freezeSecond();
    Http::preventStrayRequests();
    $connection = anicaConnectionExpiringIn(60);
    $otherProcess = Cache::lock("credentials:renew:{$connection->id}", 60);
    expect($otherProcess->get())->toBeTrue();

    Sleep::fake();
    Sleep::whenFakingSleep(function () use ($connection, $otherProcess) {
        Credential::query()->where('connection_id', $connection->id)->sole()->update([
            'token' => 'rotated-token',
            'refresh_token' => 'rotated-refresh-token',
            'expires_at' => now()->addDays(7),
        ]);
        $otherProcess->release();
    });

    $credentials = app(StoredCredentialSupplier::class)->usableCredentials($connection);

    expect($credentials->token)->toBe('rotated-token')
        ->and($credentials->refreshToken)->toBe('rotated-refresh-token');
    Http::assertNothingSent();
});

test('never supplies credentials from a model that has gone stale', function () {
    $this->freezeSecond();
    Http::preventStrayRequests();
    $connection = anicaConnectionExpiringIn(60)->load('credential');
    Credential::query()->where('connection_id', $connection->id)->sole()->update([
        'token' => 'rotated-token',
        'expires_at' => now()->addDays(7),
    ]);

    $credentials = app(StoredCredentialSupplier::class)->usableCredentials($connection);

    expect($credentials->token)->toBe('rotated-token');
    Http::assertNothingSent();
});

test('gives up with a retryable error when another renewal keeps holding the lock', function () {
    $this->freezeSecond();
    Http::preventStrayRequests();
    $connection = anicaConnectionExpiringIn(60);
    Cache::lock("credentials:renew:{$connection->id}", 600)->get();
    Sleep::fake(syncWithCarbon: true);

    expect(fn () => app(StoredCredentialSupplier::class)->usableCredentials($connection))
        ->toThrow(ProviderException::class, 'still being renewed');
    Http::assertNothingSent();
});

test('a failed renewal leaves the stored credentials untouched', function () {
    $this->freezeSecond();
    Http::preventStrayRequests();
    Http::fake(['issuer.configured.test/oauth2/token' => Http::response([], 503)]);
    $connection = anicaConnectionExpiringIn(60);

    expect(fn () => app(StoredCredentialSupplier::class)->usableCredentials($connection))
        ->toThrow(ProviderException::class, 'Anica could not renew the credentials (HTTP 503).');

    $stored = Credential::query()->where('connection_id', $connection->id)->sole();
    expect($stored->token)->toBe('access-token-1')
        ->and($stored->refresh_token)->toBe('refresh-token-1');
});

test('each account renews with its own refresh token and leaves the other alone', function () {
    $this->freezeSecond();
    fakeAnicaRenewal();
    $first = anicaConnectionExpiringIn(60, 'first-access', 'first-refresh');
    $second = anicaConnectionExpiringIn(60, 'second-access', 'second-refresh');

    app(StoredCredentialSupplier::class)->usableCredentials($first);

    Http::assertSent(fn (Request $request) => $request['refresh_token'] === 'first-refresh');
    expect($second->credential->fresh()->token)->toBe('second-access')
        ->and($second->credential->fresh()->refresh_token)->toBe('second-refresh');
});

test('refuses a disconnected account and an account without credentials', function (Closure $makeConnection, string $message) {
    Http::preventStrayRequests();
    $connection = $makeConnection();

    expect(fn () => app(StoredCredentialSupplier::class)->usableCredentials($connection))
        ->toThrow(ReauthorizationRequiredException::class, $message);
    Http::assertNothingSent();
})->with([
    'disconnected' => [
        fn () => tap(Connection::factory()->disconnected()->create(), fn (Connection $connection) => Credential::factory()->for($connection)->create()),
        'This account is disconnected.',
    ],
    'no credentials' => [fn () => Connection::factory()->create(), 'This account has no stored credentials.'],
]);

test('credentials that expire and cannot be renewed require reauthorization', function () {
    $this->freezeSecond();
    Http::preventStrayRequests();
    $registry = new ProviderRegistry(app());
    $registry->register('pat', fn () => new FakeAnimeProvider('pat'), fn () => new FakePersonalAccessTokenAuthentication);
    $connection = Connection::factory()->create(['provider' => 'pat']);
    Credential::factory()->for($connection)->personalAccessToken()->create(['expires_at' => now()->subDay()]);

    expect(fn () => (new StoredCredentialSupplier($registry))->usableCredentials($connection))
        ->toThrow(ReauthorizationRequiredException::class, 'expired and cannot be renewed');
    Http::assertNothingSent();
});

test('credentials without a known expiry are never renewed', function () {
    Http::preventStrayRequests();
    $registry = new ProviderRegistry(app());
    $registry->register('pat', fn () => new FakeAnimeProvider('pat'), fn () => new FakePersonalAccessTokenAuthentication);
    $connection = Connection::factory()->create(['provider' => 'pat']);
    Credential::factory()->for($connection)->personalAccessToken()->create(['token' => 'pat-token']);

    $credentials = (new StoredCredentialSupplier($registry))->usableCredentials($connection);

    expect($credentials->token)->toBe('pat-token')
        ->and($credentials->refreshToken)->toBeNull()
        ->and($credentials->expiresAt)->toBeNull();
    Http::assertNothingSent();
});

test('a rejected refresh token requires reauthorization and is never presented again', function () {
    $this->freezeSecond();
    Http::preventStrayRequests();
    Http::fake(['issuer.configured.test/oauth2/token' => Http::response(['error' => 'invalid_grant'], 400)]);
    $connection = anicaConnectionExpiringIn(60);
    $supplier = app(StoredCredentialSupplier::class);

    expect(fn () => $supplier->usableCredentials($connection))
        ->toThrow(ReauthorizationRequiredException::class, 'Anica rejected the refresh token.');
    expect(fn () => $supplier->usableCredentials($connection))
        ->toThrow(ReauthorizationRequiredException::class, 'must be authorized again');

    $stored = Credential::query()->where('connection_id', $connection->id)->sole();
    expect($connection->fresh()->status)->toBe(ConnectionStatus::ReauthorizationRequired)
        ->and($stored->refresh_token)->toBeNull();
    Http::assertSentCount(1);
});

test('a renewal whose outcome is unknown requires reauthorization and is never replayed', function (?Closure $cause) {
    $this->freezeSecond();
    Http::preventStrayRequests();
    $attempts = 0;
    Http::fake(['issuer.configured.test/oauth2/token' => function () use (&$attempts, $cause) {
        $attempts++;

        throw new ConnectionException('Connection failed', 0, $cause === null ? null : $cause());
    }]);
    $connection = anicaConnectionExpiringIn(60);
    $supplier = app(StoredCredentialSupplier::class);

    expect(fn () => $supplier->usableCredentials($connection))
        ->toThrow(ReauthorizationRequiredException::class, 'unknown whether Anica replaced them');
    expect(fn () => $supplier->usableCredentials($connection))
        ->toThrow(ReauthorizationRequiredException::class, 'must be authorized again');

    expect($connection->fresh()->status)->toBe(ConnectionStatus::ReauthorizationRequired)
        ->and(Credential::query()->where('connection_id', $connection->id)->sole()->refresh_token)->toBeNull()
        ->and($attempts)->toBe(1);
})->with([
    'timed out waiting for the response' => [fn () => new NetworkTimeoutException('timed out', new GuzzleRequest('POST', 'https://issuer.configured.test/oauth2/token'))],
    'no details about the failure' => [null],
]);

test('a failure that never reached Anica keeps the credentials and allows trying again later', function () {
    $this->freezeSecond();
    Http::preventStrayRequests();
    $attempts = 0;
    Http::fake(['issuer.configured.test/oauth2/token' => function () use (&$attempts) {
        $attempts++;

        throw new ConnectionException('Connection failed', 0, new ConnectException('refused', new GuzzleRequest('POST', 'https://issuer.configured.test/oauth2/token')));
    }]);
    $connection = anicaConnectionExpiringIn(60);
    $supplier = app(StoredCredentialSupplier::class);

    expect(fn () => $supplier->usableCredentials($connection))->toThrow(ProviderException::class, 'Anica could not be reached.');
    expect(fn () => $supplier->usableCredentials($connection))->toThrow(ProviderException::class, 'Anica could not be reached.');

    expect($connection->fresh()->status)->toBe(ConnectionStatus::Connected)
        ->and(Credential::query()->where('connection_id', $connection->id)->sole()->refresh_token)->toBe('refresh-token-1')
        ->and($attempts)->toBe(2);
});

test('a caller that waited for a renewal that was rejected does not replay the refresh token', function () {
    $this->freezeSecond();
    Http::preventStrayRequests();
    $connection = anicaConnectionExpiringIn(60);
    $otherProcess = Cache::lock("credentials:renew:{$connection->id}", 60);
    expect($otherProcess->get())->toBeTrue();

    Sleep::fake();
    Sleep::whenFakingSleep(function () use ($connection, $otherProcess) {
        Connection::query()->whereKey($connection->id)->update(['status' => ConnectionStatus::ReauthorizationRequired]);
        Credential::query()->where('connection_id', $connection->id)->update(['refresh_token' => null]);
        $otherProcess->release();
    });

    expect(fn () => app(StoredCredentialSupplier::class)->usableCredentials($connection))
        ->toThrow(ReauthorizationRequiredException::class, 'must be authorized again');
    Http::assertNothingSent();
});

test('an account flagged for reauthorization is not contacted even while its access token is valid', function () {
    $this->freezeSecond();
    Http::preventStrayRequests();
    $connection = anicaConnectionExpiringIn(86400);
    $connection->update(['status' => ConnectionStatus::ReauthorizationRequired]);

    expect(fn () => app(StoredCredentialSupplier::class)->usableCredentials($connection))
        ->toThrow(ReauthorizationRequiredException::class, 'must be authorized again');
    Http::assertNothingSent();
});

test('a renewed pair that cannot be saved requires reauthorization because the old token is consumed', function () {
    $this->freezeSecond();
    fakeAnicaRenewal();
    Sleep::fake();
    $connection = anicaConnectionExpiringIn(60);
    Credential::updating(fn () => throw new RuntimeException('disk full'));

    try {
        expect(fn () => app(StoredCredentialSupplier::class)->usableCredentials($connection))
            ->toThrow(ReauthorizationRequiredException::class, 'could not be saved');
    } finally {
        Credential::flushEventListeners();
    }

    expect($connection->fresh()->status)->toBe(ConnectionStatus::ReauthorizationRequired)
        ->and(Credential::query()->where('connection_id', $connection->id)->sole()->refresh_token)->toBeNull();
    Http::assertSentCount(1);
});

test('credentials that expire and cannot be renewed flag the account, while a disconnected one stays disconnected', function () {
    $this->freezeSecond();
    Http::preventStrayRequests();
    $registry = new ProviderRegistry(app());
    $registry->register('pat', fn () => new FakeAnimeProvider('pat'), fn () => new FakePersonalAccessTokenAuthentication);
    $expired = Connection::factory()->create(['provider' => 'pat']);
    Credential::factory()->for($expired)->personalAccessToken()->create(['expires_at' => now()->subDay()]);
    $disconnected = Connection::factory()->disconnected()->create(['provider' => 'pat']);
    $supplier = new StoredCredentialSupplier($registry);

    expect(fn () => $supplier->usableCredentials($expired))->toThrow(ReauthorizationRequiredException::class);
    expect(fn () => $supplier->usableCredentials($disconnected))->toThrow(ReauthorizationRequiredException::class);

    expect($expired->fresh()->status)->toBe(ConnectionStatus::ReauthorizationRequired)
        ->and($disconnected->fresh()->status)->toBe(ConnectionStatus::Disconnected);
});

/**
 * Create a MyAnimeList connection, and the app it renews with, whose credentials expire after the given number of seconds.
 */
function myAnimeListConnectionExpiringIn(int $seconds): Connection
{
    ProviderConfiguration::factory()->oauthApp()->create();
    $connection = Connection::factory()->create(['provider' => 'mal']);
    Credential::factory()->for($connection)->create([
        'authentication_type' => AuthenticationType::AuthorizationCode,
        'token' => 'access-token-1',
        'refresh_token' => 'refresh-token-1',
        'scopes' => null,
        'expires_at' => now()->addSeconds($seconds),
    ]);

    return $connection;
}

test('renews MyAnimeList credentials once they expire within a week, because its expiry time is not relied on', function (int $secondsLeft, bool $renewed) {
    $this->freezeSecond();
    Http::preventStrayRequests();
    Http::fake(['myanimelist.net/v1/oauth2/token' => Http::response(MyAnimeListFixtures::tokens(['access_token' => 'access-token-2', 'refresh_token' => 'refresh-token-2']))]);
    $connection = myAnimeListConnectionExpiringIn($secondsLeft);

    $credentials = app(StoredCredentialSupplier::class)->usableCredentials($connection);

    expect($credentials->token)->toBe($renewed ? 'access-token-2' : 'access-token-1');
    $renewed ? Http::assertSentCount(1) : Http::assertNothingSent();
    expect(Credential::query()->where('connection_id', $connection->id)->sole()->refresh_token)->toBe($renewed ? 'refresh-token-2' : 'refresh-token-1');
})->with([
    'already expired' => [-60, true],
    'an hour left' => [3600, true],
    'a week left' => [604800, true],
    'just over a week left' => [604801, false],
    'a month left' => [2592000, false],
]);

test('keeps using MyAnimeList credentials that still have time when an early renewal fails without touching them', function (Closure $failure) {
    $this->freezeSecond();
    Http::preventStrayRequests();
    Http::fake(['myanimelist.net/v1/oauth2/token' => $failure]);
    $connection = myAnimeListConnectionExpiringIn(5 * 86400);

    $credentials = app(StoredCredentialSupplier::class)->usableCredentials($connection);

    $stored = Credential::query()->where('connection_id', $connection->id)->sole();
    expect($credentials->token)->toBe('access-token-1')
        ->and($stored->token)->toBe('access-token-1')
        ->and($stored->refresh_token)->toBe('refresh-token-1')
        ->and($connection->fresh()->status)->toBe(ConnectionStatus::Connected);
})->with([
    'MyAnimeList is down' => [fn () => Http::response([], 503)],
    'MyAnimeList cannot be reached' => [fn () => throw new ConnectionException('Connection failed', 0, new ConnectException('refused', new GuzzleRequest('POST', 'https://myanimelist.net/v1/oauth2/token')))],
    'the client ID is not accepted' => [fn () => Http::response(['error' => 'invalid_client'], 401)],
]);

test('renews again at the next request after an early renewal failed', function () {
    $this->freezeSecond();
    Http::preventStrayRequests();
    Http::fake(['myanimelist.net/v1/oauth2/token' => Http::sequence()
        ->push([], 503)
        ->push(MyAnimeListFixtures::tokens(['access_token' => 'access-token-2', 'refresh_token' => 'refresh-token-2']))]);
    $connection = myAnimeListConnectionExpiringIn(5 * 86400);
    $supplier = app(StoredCredentialSupplier::class);

    $first = $supplier->usableCredentials($connection);
    $second = $supplier->usableCredentials($connection);

    expect($first->token)->toBe('access-token-1')
        ->and($second->token)->toBe('access-token-2');
    Http::assertSentCount(2);
});

test('fails a MyAnimeList renewal that cannot be made once the token is about to lapse', function () {
    $this->freezeSecond();
    Http::preventStrayRequests();
    Http::fake(['myanimelist.net/v1/oauth2/token' => Http::response([], 503)]);
    $connection = myAnimeListConnectionExpiringIn(60);

    expect(fn () => app(StoredCredentialSupplier::class)->usableCredentials($connection))
        ->toThrow(ProviderException::class, 'MyAnimeList could not renew the credentials (HTTP 503).');

    expect(Credential::query()->where('connection_id', $connection->id)->sole()->refresh_token)->toBe('refresh-token-1');
});

test('an early renewal that MyAnimeList rejects still requires reauthorization while the access token is valid', function () {
    $this->freezeSecond();
    Http::preventStrayRequests();
    Http::fake(['myanimelist.net/v1/oauth2/token' => Http::response(['error' => 'invalid_grant'], 400)]);
    $connection = myAnimeListConnectionExpiringIn(5 * 86400);

    expect(fn () => app(StoredCredentialSupplier::class)->usableCredentials($connection))
        ->toThrow(ReauthorizationRequiredException::class, 'MyAnimeList rejected the refresh token.');

    expect($connection->fresh()->status)->toBe(ConnectionStatus::ReauthorizationRequired)
        ->and(Credential::query()->where('connection_id', $connection->id)->sole()->refresh_token)->toBeNull();
});
