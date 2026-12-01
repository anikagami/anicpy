<?php

use App\Enums\ConnectionStatus;
use App\Enums\DeviceAuthorizationState;
use App\Events\ConnectionPaired;
use App\Integrations\Data\RemoteAccount;
use App\Integrations\Enums\AuthenticationType;
use App\Integrations\Exceptions\ProviderException;
use App\Integrations\Exceptions\UnknownProviderException;
use App\Integrations\Pairing\AuthorizationCodePairing;
use App\Integrations\ProviderRegistry;
use App\Models\Connection;
use App\Models\Credential;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeAnimeProvider;
use Tests\Support\FakeAuthorizationCodeAuthentication;
use Tests\Support\FakePersonalAccessTokenAuthentication;

beforeEach(function () {
    Storage::fake('backups');
    $this->authentication = new FakeAuthorizationCodeAuthentication;
    app(ProviderRegistry::class)->register(
        'fake',
        fn () => new FakeAnimeProvider('fake', accounts: ['token-for-valid' => new RemoteAccount('42', 'akira')]),
        fn () => $this->authentication,
    );
});

/**
 * Start a pairing with the fake provider and get the state the administrator would come back with.
 */
function startFakePairing(FakeAuthorizationCodeAuthentication $authentication, ?Connection $reconnecting = null): string
{
    app(AuthorizationCodePairing::class)->start('fake', $reconnecting);

    return $authentication->state;
}

test('starting a pairing sends the administrator to the address the provider builds, with a fresh state and verifier each time', function () {
    $pairing = app(AuthorizationCodePairing::class);

    $firstUrl = $pairing->start('fake');
    $first = [$this->authentication->state, $this->authentication->codeVerifier];
    $pairing->start('fake');

    expect($firstUrl)->toBe("https://provider.test/authorize?state={$first[0]}")
        ->and($first[0])->toMatch('/^[A-Za-z0-9]{40}$/')
        ->and($first[1])->toMatch('/^[A-Za-z0-9]{64}$/')
        ->and($this->authentication->state)->not->toBe($first[0])
        ->and($this->authentication->codeVerifier)->not->toBe($first[1]);
});

test('a provider that does not pair by authorization code cannot start a pairing', function () {
    app(ProviderRegistry::class)->register('pat', fn () => new FakeAnimeProvider('pat'), fn () => new FakePersonalAccessTokenAuthentication);

    expect(fn () => app(AuthorizationCodePairing::class)->start('pat'))
        ->toThrow(ProviderException::class, 'does not pair by authorization code')
        ->and(fn () => app(AuthorizationCodePairing::class)->start('nonexistent'))
        ->toThrow(UnknownProviderException::class);
});

test('a connection of another provider cannot be reconnected through this one', function () {
    $connection = Connection::factory()->create(['provider' => 'anica']);

    expect(fn () => app(AuthorizationCodePairing::class)->start('fake', $connection))
        ->toThrow(ProviderException::class, 'The connection belongs to a different provider.');
});

test('a provider whose app is not set up starts nothing', function () {
    expect(fn () => app(AuthorizationCodePairing::class)->start('mal'))
        ->toThrow(ProviderException::class, 'The MyAnimeList app is not set up')
        ->and(session()->has('oauth.pending'))->toBeFalse();
});

test('an approval saves the connection with its encrypted credentials and queues the first backup', function () {
    $this->freezeSecond();
    Event::fake([ConnectionPaired::class]);
    $state = startFakePairing($this->authentication);

    $progress = app(AuthorizationCodePairing::class)->complete('fake', $state, 'valid', null);

    $connection = Connection::query()->sole();
    $credential = Credential::query()->sole();
    expect($progress->state)->toBe(DeviceAuthorizationState::Completed)
        ->and($progress->connection->is($connection))->toBeTrue()
        ->and($progress->reconnected)->toBeFalse()
        ->and($connection->provider)->toBe('fake')
        ->and($connection->provider_user_id)->toBe('42')
        ->and($connection->username)->toBe('akira')
        ->and($connection->status)->toBe(ConnectionStatus::Connected)
        ->and($credential->connection_id)->toBe($connection->id)
        ->and($credential->authentication_type)->toBe(AuthenticationType::AuthorizationCode)
        ->and($credential->token)->toBe('token-for-valid')
        ->and($credential->refresh_token)->toBe('refresh-for-valid')
        ->and($credential->expires_at->equalTo(now()->addDays(31)))->toBeTrue()
        ->and(DB::table('credentials')->value('token'))->not->toContain('token-for-valid');
    Event::assertDispatched(ConnectionPaired::class, fn (ConnectionPaired $event) => $event->connection->is($connection) && ! $event->reconnected);
});

test('the code is exchanged with the verifier that went out with the authorization', function () {
    $state = startFakePairing($this->authentication);

    app(AuthorizationCodePairing::class)->complete('fake', $state, 'valid', null);

    expect($this->authentication->exchanges)->toBe([['code' => 'valid', 'codeVerifier' => $this->authentication->codeVerifier]]);
});

test('a pairing can only be returned to once', function () {
    $state = startFakePairing($this->authentication);
    $pairing = app(AuthorizationCodePairing::class);

    $pairing->complete('fake', $state, 'valid', null);
    $second = $pairing->complete('fake', $state, 'valid', null);

    expect($second->state)->toBe(DeviceAuthorizationState::Failed)
        ->and($second->message)->toBe('This authorization is not valid any more. Add the account again.')
        ->and($this->authentication->exchanges)->toHaveCount(1);
});

test('a return that names no pairing of this session ends as failed without contacting anyone', function (string $state) {
    startFakePairing($this->authentication);
    Http::preventStrayRequests();

    $progress = app(AuthorizationCodePairing::class)->complete('fake', $state, 'valid', null);

    expect($progress->state)->toBe(DeviceAuthorizationState::Failed)
        ->and($progress->message)->toBe('This authorization is not valid any more. Add the account again.')
        ->and($this->authentication->exchanges)->toBe([])
        ->and(Connection::query()->count())->toBe(0);
})->with([
    'a state that was never issued' => [str_repeat('a', 40)],
    'an empty state' => [''],
    'a state with the separator of a session key' => ['oauth.pending'],
    'a state of the wrong length' => ['short'],
]);

test('a return to the callback of another provider ends as failed and uses the pairing up', function () {
    $state = startFakePairing($this->authentication);
    $pairing = app(AuthorizationCodePairing::class);

    $wrongCallback = $pairing->complete('mal', $state, 'valid', null);
    $retried = $pairing->complete('fake', $state, 'valid', null);

    expect($wrongCallback->state)->toBe(DeviceAuthorizationState::Failed)
        ->and($retried->state)->toBe(DeviceAuthorizationState::Failed)
        ->and($this->authentication->exchanges)->toBe([])
        ->and(Connection::query()->count())->toBe(0);
});

test('a denial is reported as denied without exchanging anything', function () {
    $state = startFakePairing($this->authentication);

    $progress = app(AuthorizationCodePairing::class)->complete('fake', $state, null, 'access_denied');

    expect($progress->state)->toBe(DeviceAuthorizationState::Denied)
        ->and($progress->message)->toBe('The connection was denied in Fake. Add the account again.')
        ->and($this->authentication->exchanges)->toBe([])
        ->and(Connection::query()->count())->toBe(0);
});

test('any other error is shown only as a short code', function (string $error, string $shown) {
    $state = startFakePairing($this->authentication);

    $progress = app(AuthorizationCodePairing::class)->complete('fake', $state, null, $error);

    expect($progress->state)->toBe(DeviceAuthorizationState::Failed)
        ->and($progress->message)->toBe("Fake refused the connection ({$shown}). Add the account again.");
})->with([
    'a code' => ['server_error', 'server_error'],
    'text that is not a code' => ['Something <b>broke</b>', 'unknown_error'],
]);

test('a return without a code ends as failed', function (?string $code) {
    $state = startFakePairing($this->authentication);

    $progress = app(AuthorizationCodePairing::class)->complete('fake', $state, $code, null);

    expect($progress->state)->toBe(DeviceAuthorizationState::Failed)
        ->and($progress->message)->toBe('Fake did not send an authorization code. Add the account again.')
        ->and($this->authentication->exchanges)->toBe([]);
})->with([
    'no code' => [null],
    'a blank code' => ['  '],
]);

test('a code the provider refuses saves nothing', function () {
    $state = startFakePairing($this->authentication);

    $progress = app(AuthorizationCodePairing::class)->complete('fake', $state, 'forged', null);

    expect($progress->state)->toBe(DeviceAuthorizationState::Failed)
        ->and($progress->message)->toBe('The provider refused the authorization code (invalid_grant). Add the account again.')
        ->and(Connection::query()->count())->toBe(0)
        ->and(Credential::query()->count())->toBe(0);
});

test('credentials the provider cannot identify save nothing', function () {
    app(ProviderRegistry::class)->register('fake', fn () => new FakeAnimeProvider('fake'), fn () => $this->authentication);
    $state = startFakePairing($this->authentication);

    $progress = app(AuthorizationCodePairing::class)->complete('fake', $state, 'valid', null);

    expect($progress->state)->toBe(DeviceAuthorizationState::Failed)
        ->and($progress->message)->toBe('The approval could not be completed: The provider rejected the credentials. Add the account again.')
        ->and(Connection::query()->count())->toBe(0)
        ->and(Credential::query()->count())->toBe(0);
});

test('a reconnect replaces the credentials of the same account and keeps its history', function () {
    $connection = Connection::factory()->reauthorizationRequired()->create(['provider' => 'fake', 'provider_user_id' => '42', 'username' => 'old-name']);
    Credential::factory()->for($connection)->create(['token' => 'old-token']);
    Event::fake([ConnectionPaired::class]);
    $state = startFakePairing($this->authentication, $connection);

    $progress = app(AuthorizationCodePairing::class)->complete('fake', $state, 'valid', null);

    expect($progress->state)->toBe(DeviceAuthorizationState::Completed)
        ->and($progress->reconnected)->toBeTrue()
        ->and(Connection::query()->count())->toBe(1)
        ->and($connection->fresh()->status)->toBe(ConnectionStatus::Connected)
        ->and($connection->fresh()->username)->toBe('akira')
        ->and(Credential::query()->sole()->token)->toBe('token-for-valid');
    Event::assertDispatched(ConnectionPaired::class, fn (ConnectionPaired $event) => $event->connection->is($connection) && $event->reconnected);
});

test('a reconnect refuses an approval for a different account and keeps the credentials it has', function () {
    $connection = Connection::factory()->reauthorizationRequired()->create(['provider' => 'fake', 'provider_user_id' => '99', 'username' => 'other']);
    Credential::factory()->for($connection)->create(['token' => 'old-token']);
    $state = startFakePairing($this->authentication, $connection);

    $progress = app(AuthorizationCodePairing::class)->complete('fake', $state, 'valid', null);

    expect($progress->state)->toBe(DeviceAuthorizationState::Failed)
        ->and($progress->message)->toBe('The approval was for a different account (akira) than the one being reconnected (other). Reconnect the account again.')
        ->and(Connection::query()->count())->toBe(1)
        ->and($connection->fresh()->status)->toBe(ConnectionStatus::ReauthorizationRequired)
        ->and(Credential::query()->sole()->token)->toBe('old-token');
});

test('a reconnect whose connection was removed meanwhile ends as failed without exchanging the code', function () {
    $connection = Connection::factory()->reauthorizationRequired()->create(['provider' => 'fake', 'provider_user_id' => '42']);
    $state = startFakePairing($this->authentication, $connection);
    $connection->delete();

    $progress = app(AuthorizationCodePairing::class)->complete('fake', $state, 'valid', null);

    expect($progress->state)->toBe(DeviceAuthorizationState::Failed)
        ->and($progress->message)->toBe('That connection no longer exists.')
        ->and($this->authentication->exchanges)->toBe([])
        ->and(Connection::query()->count())->toBe(0);
});

test('starting a pairing replaces the one that was waiting', function () {
    $first = startFakePairing($this->authentication);
    $second = startFakePairing($this->authentication);
    $pairing = app(AuthorizationCodePairing::class);

    $late = $pairing->complete('fake', $first, 'valid', null);
    $current = $pairing->complete('fake', $second, 'valid', null);

    expect($late->state)->toBe(DeviceAuthorizationState::Failed)
        ->and($current->state)->toBe(DeviceAuthorizationState::Completed);
});

test('a pasted address finishes the pairing whatever host the browser was sent to', function () {
    $state = startFakePairing($this->authentication);

    $progress = app(AuthorizationCodePairing::class)->completeFromLink("http://localhost:9/nowhere?code=valid&state={$state}");

    expect($progress->state)->toBe(DeviceAuthorizationState::Completed)
        ->and($progress->connection->username)->toBe('akira')
        ->and($this->authentication->exchanges)->toBe([['code' => 'valid', 'codeVerifier' => $this->authentication->codeVerifier]])
        ->and(app(AuthorizationCodePairing::class)->awaiting())->toBeNull();
});

test('a pasted refusal is reported as the callback reports it', function () {
    $state = startFakePairing($this->authentication);

    $progress = app(AuthorizationCodePairing::class)->completeFromLink("http://localhost:9/?error=access_denied&state={$state}");

    expect($progress->state)->toBe(DeviceAuthorizationState::Denied)
        ->and($progress->message)->toBe('The connection was denied in Fake. Add the account again.')
        ->and($this->authentication->exchanges)->toBe([]);
});

test('pasting something that is not the address of a return changes nothing, so the right address can still be pasted', function (string $text) {
    $state = startFakePairing($this->authentication);
    $pairing = app(AuthorizationCodePairing::class);

    $wrong = $pairing->completeFromLink(str_replace('{state}', $state, $text));
    $right = $pairing->completeFromLink("http://localhost:9/?code=valid&state={$state}");

    expect($wrong)->toBeNull()
        ->and($right->state)->toBe(DeviceAuthorizationState::Completed);
})->with([
    'text that is not an address' => ['hello'],
    'the authorization page, which has a state but no code' => ['https://provider.test/authorize?state={state}'],
]);

test('a pasted address of a state this session never issued ends as failed without contacting anyone', function (string $state) {
    startFakePairing($this->authentication);

    $progress = app(AuthorizationCodePairing::class)->completeFromLink("http://localhost:9/?code=valid&state={$state}");

    expect($progress->state)->toBe(DeviceAuthorizationState::Failed)
        ->and($progress->message)->toBe('This authorization is not valid any more. Add the account again.')
        ->and($this->authentication->exchanges)->toBe([]);
})->with([
    'a state that was never issued' => [str_repeat('a', 40)],
    'a state with the separator of a session key' => ['oauth.pending'],
]);

test('a started pairing is awaited for fifteen minutes, with the connection a reconnect is for', function () {
    $this->freezeSecond();
    $connection = Connection::factory()->create(['provider' => 'fake']);
    $pairing = app(AuthorizationCodePairing::class);

    $nothingStarted = $pairing->awaiting();
    startFakePairing($this->authentication, $connection);
    $this->travel(15)->minutes();
    $justInTime = $pairing->awaiting();
    $this->travel(1)->second();
    $tooLate = $pairing->awaiting();

    expect($nothingStarted)->toBeNull()
        ->and($justInTime->provider)->toBe('fake')
        ->and($justInTime->connectionId)->toBe($connection->id)
        ->and($tooLate)->toBeNull();
});

test('abandoning refuses a return to the pairing that was waiting', function () {
    $state = startFakePairing($this->authentication);
    $pairing = app(AuthorizationCodePairing::class);

    $pairing->abandon();
    $progress = $pairing->completeFromLink("http://localhost:9/?code=valid&state={$state}");

    expect($pairing->awaiting())->toBeNull()
        ->and($progress->state)->toBe(DeviceAuthorizationState::Failed)
        ->and($this->authentication->exchanges)->toBe([]);
});
