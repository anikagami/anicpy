<?php

use App\Backup\BackupSettings;
use App\Enums\BackupSchedule;
use App\Enums\BackupTrigger;
use App\Enums\ConnectionStatus;
use App\Enums\DeviceAuthorizationState;
use App\Events\ConnectionPaired;
use App\Integrations\Enums\AuthenticationType;
use App\Integrations\Exceptions\ProviderException;
use App\Integrations\Exceptions\UnknownProviderException;
use App\Integrations\Pairing\DevicePairing;
use App\Integrations\Pairing\PairedConnectionSaver;
use App\Integrations\ProviderRegistry;
use App\Jobs\RunBackup;
use App\Models\BackupRun;
use App\Models\Connection;
use App\Models\Credential;
use App\Models\DeviceAuthorization;
use App\Models\ListVersion;
use App\Models\ProviderConfiguration;
use App\Models\Snapshot;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AnicaFixtures;
use Tests\Support\FakeAnimeProvider;
use Tests\Support\FakePersonalAccessTokenAuthentication;

beforeEach(function () {
    config()->set('integrations.anica.issuer_url', 'https://issuer.configured.test');
    config()->set('integrations.anica.api_url', 'https://api.configured.test/v9');
});

test('starting a pairing persists the device code as a pending session that may be polled after one interval', function () {
    $this->freezeSecond();
    Http::preventStrayRequests();
    Http::fake(['issuer.configured.test/oauth2/device/code' => Http::response(AnicaFixtures::deviceCode())]);

    $authorization = app(DevicePairing::class)->start('anica')->fresh();

    expect($authorization->providerConfiguration->provider)->toBe('anica')
        ->and($authorization->connection_id)->toBeNull()
        ->and($authorization->device_code)->toBe('device-code-secret')
        ->and($authorization->user_code)->toBe('ABCD-1234')
        ->and($authorization->verification_uri)->toBe('https://issuer.configured.test/oauth2/device')
        ->and($authorization->verification_uri_complete)->toBe('https://issuer.configured.test/oauth2/device?user_code=ABCD-1234')
        ->and($authorization->state)->toBe(DeviceAuthorizationState::Pending)
        ->and($authorization->expires_at->equalTo(now()->addSeconds(600)))->toBeTrue()
        ->and($authorization->polling_interval)->toBe(5)
        ->and($authorization->next_poll_at->equalTo(now()->addSeconds(5)))->toBeTrue();
    expect(DB::table('device_authorizations')->value('device_code'))->not->toContain('device-code-secret');
});

test('the session follows the expiry and interval the provider returned', function () {
    $this->freezeSecond();
    Http::preventStrayRequests();
    Http::fake(['issuer.configured.test/oauth2/device/code' => Http::response(AnicaFixtures::deviceCode(['expires_in' => 900, 'interval' => 10]))]);

    $authorization = app(DevicePairing::class)->start('anica')->fresh();

    expect($authorization->expires_at->equalTo(now()->addSeconds(900)))->toBeTrue()
        ->and($authorization->polling_interval)->toBe(10)
        ->and($authorization->next_poll_at->equalTo(now()->addSeconds(10)))->toBeTrue();
});

test('the preconfigured Anica configuration is restored when it is missing at pairing time', function () {
    ProviderConfiguration::query()->where('provider', 'anica')->delete();
    Http::preventStrayRequests();
    Http::fake(['issuer.configured.test/oauth2/device/code' => Http::response(AnicaFixtures::deviceCode())]);

    $authorization = app(DevicePairing::class)->start('anica');

    expect($authorization->providerConfiguration->client_id)->toBe('1e74e468-586c-4634-af6a-5aaf2d85c825');
});

test('nothing is persisted when the provider refuses the request', function () {
    Http::preventStrayRequests();
    Http::fake(['issuer.configured.test/oauth2/device/code' => Http::response(['error' => 'invalid_scope'], 400)]);

    expect(fn () => app(DevicePairing::class)->start('anica'))
        ->toThrow(ProviderException::class, 'invalid_scope');
    expect(DeviceAuthorization::query()->count())->toBe(0);
});

test('rejects verification links that are not web addresses and persists nothing', function (array $overrides) {
    Http::preventStrayRequests();
    Http::fake(['issuer.configured.test/oauth2/device/code' => Http::response(AnicaFixtures::deviceCode($overrides))]);

    expect(fn () => app(DevicePairing::class)->start('anica'))
        ->toThrow(ProviderException::class, 'verification link that is not a web address');
    expect(DeviceAuthorization::query()->count())->toBe(0);
})->with([
    'script link' => [['verification_uri' => 'javascript:alert(1)']],
    'script complete link' => [['verification_uri_complete' => 'javascript:alert(1)']],
    'file link' => [['verification_uri' => 'file:///etc/passwd']],
    'relative link' => [['verification_uri' => '/oauth2/device']],
]);

test('a provider that does not pair by device code cannot start a pairing', function () {
    $registry = new ProviderRegistry(app());
    $registry->register('pat', fn () => new FakeAnimeProvider('pat'), fn () => new FakePersonalAccessTokenAuthentication);
    Http::preventStrayRequests();

    expect(fn () => (new DevicePairing($registry, app(PairedConnectionSaver::class)))->start('pat'))
        ->toThrow(ProviderException::class, 'does not pair by device authorization');
    Http::assertNothingSent();
});

test('an unknown provider cannot start a pairing', function () {
    Http::preventStrayRequests();

    expect(fn () => app(DevicePairing::class)->start('nonexistent'))
        ->toThrow(UnknownProviderException::class);
    Http::assertNothingSent();
});

function pairingSession(array $attributes = []): DeviceAuthorization
{
    return DeviceAuthorization::factory()
        ->for(ProviderConfiguration::query()->where('provider', 'anica')->sole())
        ->create($attributes);
}

function fakeTokenEndpoint(int $status, array $body): void
{
    Http::preventStrayRequests();
    Http::fake(['issuer.configured.test/oauth2/token' => Http::response($body, $status)]);
}

test('does not ask the provider before the next permitted poll', function () {
    $this->freezeSecond();
    fakeTokenEndpoint(400, ['error' => 'authorization_pending']);
    $session = pairingSession(['next_poll_at' => now()->addSeconds(5)]);

    $progress = app(DevicePairing::class)->poll($session);

    expect($progress->isPending())->toBeTrue()
        ->and($progress->nextPollAt->equalTo(now()->addSeconds(5)))->toBeTrue();
    Http::assertNothingSent();
});

test('claims the next poll before asking so that repeated polls reach the provider once per interval', function () {
    $this->freezeSecond();
    fakeTokenEndpoint(400, ['error' => 'authorization_pending']);
    $session = pairingSession(['polling_interval' => 5, 'next_poll_at' => now()]);
    $pairing = app(DevicePairing::class);

    $first = $pairing->poll($session);
    $second = $pairing->poll($session);
    $this->travel(5)->seconds();
    $third = $pairing->poll($session);

    expect($first->isPending())->toBeTrue()
        ->and($second->isPending())->toBeTrue()
        ->and($third->isPending())->toBeTrue()
        ->and($session->fresh()->next_poll_at->equalTo(now()->addSeconds(5)))->toBeTrue();
    Http::assertSentCount(2);
});

test('a slow-down lengthens the interval for this and every later wait', function () {
    $this->freezeSecond();
    fakeTokenEndpoint(400, ['error' => 'slow_down']);
    $session = pairingSession(['polling_interval' => 5, 'next_poll_at' => now()]);
    $pairing = app(DevicePairing::class);

    $first = $pairing->poll($session);

    expect($first->isPending())->toBeTrue()
        ->and($session->fresh()->polling_interval)->toBe(10)
        ->and($session->fresh()->next_poll_at->equalTo(now()->addSeconds(10)))->toBeTrue();

    $this->travel(5)->seconds();
    $pairing->poll($session);
    Http::assertSentCount(1);

    $this->travel(5)->seconds();
    $pairing->poll($session);

    Http::assertSentCount(2);
    expect($session->fresh()->polling_interval)->toBe(15)
        ->and($session->fresh()->next_poll_at->equalTo(now()->addSeconds(15)))->toBeTrue();
});

test('an unfinished approval keeps the session pending', function () {
    fakeTokenEndpoint(400, ['error' => 'authorization_pending']);
    $session = pairingSession();

    $progress = app(DevicePairing::class)->poll($session);

    expect($progress->isPending())->toBeTrue()
        ->and($progress->message)->toBeNull()
        ->and($session->fresh()->state)->toBe(DeviceAuthorizationState::Pending);
});

test('a denial ends the session and later polls no longer ask the provider', function () {
    fakeTokenEndpoint(401, ['error' => 'access_denied']);
    $session = pairingSession();
    $pairing = app(DevicePairing::class);

    $denied = $pairing->poll($session);
    $again = $pairing->poll($session);

    expect($denied->state)->toBe(DeviceAuthorizationState::Denied)
        ->and($again->state)->toBe(DeviceAuthorizationState::Denied)
        ->and($session->fresh()->state)->toBe(DeviceAuthorizationState::Denied);
    Http::assertSentCount(1);
});

test('an expired or invalid grant ends the session so that a fresh code is needed', function (string $error) {
    fakeTokenEndpoint(400, ['error' => $error]);
    $session = pairingSession();

    $progress = app(DevicePairing::class)->poll($session);

    expect($progress->state)->toBe(DeviceAuthorizationState::Expired)
        ->and($session->fresh()->state)->toBe(DeviceAuthorizationState::Expired);
})->with(['expired_token', 'invalid_grant']);

test('a session past its expiry ends without asking the provider', function () {
    $this->freezeSecond();
    fakeTokenEndpoint(400, ['error' => 'authorization_pending']);
    $session = pairingSession(['expires_at' => now()->addSeconds(600), 'next_poll_at' => now()]);
    $this->travel(600)->seconds();

    $progress = app(DevicePairing::class)->poll($session);

    expect($progress->state)->toBe(DeviceAuthorizationState::Expired)
        ->and($session->fresh()->state)->toBe(DeviceAuthorizationState::Expired);
    Http::assertNothingSent();
});

test('a poll that another process is already making does not ask the provider again', function () {
    fakeTokenEndpoint(400, ['error' => 'authorization_pending']);
    $session = pairingSession();
    $lock = Cache::lock("device-authorization:{$session->id}", 30);
    expect($lock->get())->toBeTrue();

    $progress = app(DevicePairing::class)->poll($session);

    expect($progress->isPending())->toBeTrue();
    Http::assertNothingSent();
    $lock->release();
});

test('a failed request keeps the session pending and still waits out the interval', function () {
    $this->freezeSecond();
    Http::preventStrayRequests();
    Http::fake(['issuer.configured.test/oauth2/token' => Http::failedConnection()]);
    $session = pairingSession(['polling_interval' => 5, 'next_poll_at' => now()]);
    $pairing = app(DevicePairing::class);

    $failed = $pairing->poll($session);
    $retry = $pairing->poll($session);

    expect($failed->isPending())->toBeTrue()
        ->and($failed->message)->toBe('Anica could not be reached.')
        ->and($failed->nextPollAt->equalTo(now()->addSeconds(5)))->toBeTrue()
        ->and($retry->message)->toBeNull()
        ->and($session->fresh()->state)->toBe(DeviceAuthorizationState::Pending);
    Http::assertSentCount(1);
});

test('polling a session that no longer exists reports it as ended without asking the provider', function () {
    fakeTokenEndpoint(400, ['error' => 'authorization_pending']);
    $session = pairingSession();
    $session->delete();

    $progress = app(DevicePairing::class)->poll($session);

    expect($progress->state)->toBe(DeviceAuthorizationState::Expired)
        ->and($progress->message)->toBe('The pairing session no longer exists.');
    Http::assertNothingSent();
});

test('cancelling discards a pending session but leaves an ended one in the history', function () {
    $pending = pairingSession();
    $denied = pairingSession(['state' => DeviceAuthorizationState::Denied]);

    app(DevicePairing::class)->cancel($pending);
    app(DevicePairing::class)->cancel($denied);

    $this->assertModelMissing($pending);
    $this->assertModelExists($denied);
});

function fakeApproval(mixed $profile = null): void
{
    Http::preventStrayRequests();
    Http::fake([
        'issuer.configured.test/oauth2/token' => Http::response(AnicaFixtures::tokens()),
        'api.configured.test/v9/me' => $profile ?? Http::response(['data' => ['id' => 4821, 'username' => 'akira']]),
    ]);
}

test('an approval saves the connection and its encrypted credentials together and consumes the session', function () {
    $this->freezeSecond();
    fakeApproval();
    Event::fake([ConnectionPaired::class]);
    $session = pairingSession();

    $progress = app(DevicePairing::class)->poll($session);

    $connection = Connection::query()->sole();
    $credential = Credential::query()->sole();
    expect($progress->state)->toBe(DeviceAuthorizationState::Completed)
        ->and($progress->connection->is($connection))->toBeTrue()
        ->and($progress->reconnected)->toBeFalse()
        ->and($connection->provider)->toBe('anica')
        ->and($connection->provider_user_id)->toBe('4821')
        ->and($connection->username)->toBe('akira')
        ->and($connection->status)->toBe(ConnectionStatus::Connected)
        ->and($credential->connection_id)->toBe($connection->id)
        ->and($credential->authentication_type)->toBe(AuthenticationType::DeviceOAuth)
        ->and($credential->token)->toBe('access-token-1')
        ->and($credential->refresh_token)->toBe('refresh-token-1')
        ->and($credential->expires_at->equalTo(now()->addDays(7)))->toBeTrue()
        ->and($credential->scopes)->toBe(['public:read', 'account:read', 'anicpy:status'])
        ->and($session->fresh()->state)->toBe(DeviceAuthorizationState::Completed);
    expect(DB::table('credentials')->value('token'))->not->toContain('access-token-1')
        ->and(DB::table('credentials')->value('refresh_token'))->not->toContain('refresh-token-1');
    Event::assertDispatched(ConnectionPaired::class, fn (ConnectionPaired $event) => $event->connection->is($connection) && ! $event->reconnected);
});

test('an approval queues the first backup and puts the account on its schedule', function () {
    $this->travelTo('2026-11-27 04:00:00');
    fakeApproval();
    Queue::fake([RunBackup::class]);
    $session = pairingSession();

    app(DevicePairing::class)->poll($session);

    $connection = Connection::query()->sole();
    Queue::assertPushed(RunBackup::class, fn (RunBackup $job) => $job->account->is($connection) && $job->trigger === BackupTrigger::Manual && ! $job->limited);
    expect($connection->next_backup_at->format('Y-m-d H:i'))->toBe('2026-12-04 '.$connection->schedule_time);
});

test('the profile lookup uses the approved credentials of that account', function () {
    fakeApproval();
    $session = pairingSession();

    app(DevicePairing::class)->poll($session);

    Http::assertSent(fn ($request) => $request->url() === 'https://api.configured.test/v9/me'
        && $request->header('Authorization') === ['Bearer access-token-1']);
});

test('an account that is already connected keeps its connection and history and receives the new credentials', function () {
    fakeApproval();
    Event::fake([ConnectionPaired::class]);
    $connection = Connection::factory()->reauthorizationRequired()->create([
        'provider' => 'anica',
        'provider_user_id' => '4821',
        'username' => 'old-name',
    ]);
    $version = ListVersion::factory()->for($connection)->create();
    $connection->ensureList()->update(['current_version_id' => $version->id]);
    Credential::factory()->for($connection)->expired()->create(['token' => 'old-token', 'refresh_token' => 'old-refresh']);
    $session = pairingSession();

    $progress = app(DevicePairing::class)->poll($session);

    $connection->refresh();
    expect($progress->state)->toBe(DeviceAuthorizationState::Completed)
        ->and($progress->reconnected)->toBeTrue()
        ->and($progress->connection->is($connection))->toBeTrue()
        ->and(Connection::query()->count())->toBe(1)
        ->and($connection->status)->toBe(ConnectionStatus::Connected)
        ->and($connection->username)->toBe('akira')
        ->and($connection->ensureList()->current_version_id)->toBe($version->id)
        ->and(Credential::query()->count())->toBe(1)
        ->and($connection->credential->token)->toBe('access-token-1')
        ->and($connection->credential->refresh_token)->toBe('refresh-token-1');
    Event::assertDispatched(ConnectionPaired::class, fn (ConnectionPaired $event) => $event->reconnected);
});

test('two accounts of one provider each get their own connection and credentials', function () {
    Event::fake([ConnectionPaired::class]);
    $pairing = app(DevicePairing::class);

    fakeApproval(Http::sequence()
        ->push(['data' => ['id' => 1, 'username' => 'first']])
        ->push(['data' => ['id' => 2, 'username' => 'second']]));
    $pairing->poll(pairingSession());
    $pairing->poll(pairingSession());

    expect(Connection::query()->count())->toBe(2)
        ->and(Credential::query()->count())->toBe(2)
        ->and(Credential::query()->distinct()->count('connection_id'))->toBe(2);
});

test('an approval whose account cannot be identified saves nothing and ends the session as failed', function (mixed $profile, string $reason) {
    fakeApproval($profile());
    Event::fake([ConnectionPaired::class]);
    $session = pairingSession();

    $progress = app(DevicePairing::class)->poll($session);

    expect($progress->state)->toBe(DeviceAuthorizationState::Failed)
        ->and($progress->message)->toBe("The approval could not be completed: {$reason}")
        ->and($session->fresh()->state)->toBe(DeviceAuthorizationState::Failed)
        ->and(Connection::query()->count())->toBe(0)
        ->and(Credential::query()->count())->toBe(0);
    Event::assertNotDispatched(ConnectionPaired::class);
})->with([
    'rejected token' => [fn () => Http::response([], 401), 'Anica rejected the access token.'],
    'server error' => [fn () => Http::response([], 500), 'Anica responded with HTTP 500.'],
    'unreachable' => [fn () => Http::failedConnection(), 'Anica could not be reached.'],
    'profile without an ID' => [fn () => Http::response(['data' => ['username' => 'akira']]), 'Anica returned a profile without an account ID and username.'],
]);

test('a failure while saving leaves no connection, credentials or backup request behind', function () {
    fakeApproval();
    Event::fake([ConnectionPaired::class]);
    $session = pairingSession();
    Credential::creating(fn () => throw new RuntimeException('disk full'));

    try {
        expect(fn () => app(DevicePairing::class)->poll($session))->toThrow(RuntimeException::class, 'disk full');
    } finally {
        Credential::flushEventListeners();
    }

    expect(Connection::query()->count())->toBe(0)
        ->and(Credential::query()->count())->toBe(0)
        ->and($session->fresh()->state)->toBe(DeviceAuthorizationState::Pending);
    Event::assertNotDispatched(ConnectionPaired::class);
});

test('a reconnect session records the connection whose credentials it may replace', function () {
    Http::preventStrayRequests();
    Http::fake(['issuer.configured.test/oauth2/device/code' => Http::response(AnicaFixtures::deviceCode())]);
    $connection = Connection::factory()->reauthorizationRequired()->create(['provider' => 'anica']);

    $session = app(DevicePairing::class)->start('anica', $connection);

    expect($session->connection_id)->toBe($connection->id)
        ->and($session->state)->toBe(DeviceAuthorizationState::Pending);
});

test('a reconnect cannot be started for a provider other than the connection\'s own', function () {
    Http::preventStrayRequests();
    $connection = Connection::factory()->create(['provider' => 'other']);

    expect(fn () => app(DevicePairing::class)->start('anica', $connection))
        ->toThrow(ProviderException::class, 'The connection belongs to a different provider.');
    Http::assertNothingSent();
    expect(DeviceAuthorization::query()->count())->toBe(0);
});

test('approving the connection\'s own account renews its credentials and retains its history', function () {
    fakeApproval();
    Event::fake([ConnectionPaired::class]);
    $connection = Connection::factory()->reauthorizationRequired()->create([
        'provider' => 'anica',
        'provider_user_id' => '4821',
        'username' => 'akira',
    ]);
    $version = ListVersion::factory()->for($connection)->create();
    $snapshot = Snapshot::factory()->for($connection)->create();
    $run = BackupRun::factory()->for($connection)->create(['snapshot_id' => $snapshot->id]);
    $connection->ensureList()->update(['current_version_id' => $version->id]);
    Credential::factory()->for($connection)->expired()->create(['token' => 'old-token']);
    $session = pairingSession(['connection_id' => $connection->id]);

    $progress = app(DevicePairing::class)->poll($session);

    $connection->refresh();
    expect($progress->state)->toBe(DeviceAuthorizationState::Completed)
        ->and($progress->reconnected)->toBeTrue()
        ->and($connection->status)->toBe(ConnectionStatus::Connected)
        ->and($connection->credential->token)->toBe('access-token-1')
        ->and($connection->ensureList()->current_version_id)->toBe($version->id);
    $this->assertModelExists($snapshot);
    $this->assertModelExists($run);
    Event::assertDispatched(ConnectionPaired::class, fn (ConnectionPaired $event) => $event->reconnected);
});

test('an approval for a different account is refused without attaching or changing any credentials', function (bool $otherAccountIsConnected) {
    fakeApproval(Http::response(['data' => ['id' => 9001, 'username' => 'someone-else']]));
    Event::fake([ConnectionPaired::class]);
    $connection = Connection::factory()->reauthorizationRequired()->create([
        'provider' => 'anica',
        'provider_user_id' => '4821',
        'username' => 'akira',
    ]);
    Credential::factory()->for($connection)->expired()->create(['token' => 'akira-old-token']);

    if ($otherAccountIsConnected) {
        $other = Connection::factory()->create(['provider' => 'anica', 'provider_user_id' => '9001', 'username' => 'someone-else']);
        Credential::factory()->for($other)->create(['token' => 'someone-elses-token']);
    }

    $session = pairingSession(['connection_id' => $connection->id]);

    $progress = app(DevicePairing::class)->poll($session);

    expect($progress->state)->toBe(DeviceAuthorizationState::Failed)
        ->and($progress->message)->toBe('The approval was for a different account (someone-else) than the one being reconnected (akira).')
        ->and($session->fresh()->state)->toBe(DeviceAuthorizationState::Failed)
        ->and($connection->fresh()->status)->toBe(ConnectionStatus::ReauthorizationRequired)
        ->and($connection->credential->token)->toBe('akira-old-token')
        ->and(Connection::query()->count())->toBe($otherAccountIsConnected ? 2 : 1)
        ->and(Credential::query()->where('token', 'access-token-1')->exists())->toBeFalse();
    if ($otherAccountIsConnected) {
        expect($other->fresh()->credential->token)->toBe('someone-elses-token');
    }
    Event::assertNotDispatched(ConnectionPaired::class);
})->with([
    'an account that is not connected' => [false],
    'an account that is connected separately' => [true],
]);

test('a new account starts on the administrator\'s defaults', function () {
    app(BackupSettings::class)->save('Asia/Jakarta', BackupSchedule::EveryTwoWeeks, 10, 90);
    fakeApproval();
    Queue::fake([RunBackup::class]);

    app(DevicePairing::class)->poll(pairingSession());

    expect(Connection::query()->sole())
        ->schedule->toBe(BackupSchedule::EveryTwoWeeks)
        ->retention_keep_last->toBe(10)
        ->retention_max_age_days->toBe(90)
        ->schedule_timezone->toBeNull();
});

test('a new account keeps its latest 3 snapshots and backs up weekly when no defaults were chosen', function () {
    fakeApproval();
    Queue::fake([RunBackup::class]);

    app(DevicePairing::class)->poll(pairingSession());

    expect(Connection::query()->sole())
        ->schedule->toBe(BackupSchedule::Weekly)
        ->schedule_time->toMatch('/^([01]\d|2[0-3]):[0-5]\d$/')
        ->retention_keep_last->toBe(3)
        ->retention_max_age_days->toBeNull();
});

test('a new account gets a random time of day that keeps clear of the provider\'s other accounts', function () {
    fakeApproval();
    Queue::fake([RunBackup::class]);
    foreach (range(0, 35) as $slot) {
        Connection::factory()->create(['schedule_time' => sprintf('%02d:%02d', intdiv($slot * 40, 60), $slot * 40 % 60)]);
    }

    app(DevicePairing::class)->poll(pairingSession());

    [$hour, $minute] = array_map(intval(...), explode(':', Connection::query()->where('provider_user_id', '4821')->sole()->schedule_time));

    expect(($hour * 60 + $minute) % 40)->toBe(20);
});

test('a reconnected account keeps its own schedule and retention whatever the defaults are now', function () {
    app(BackupSettings::class)->save('UTC', BackupSchedule::Weekly, 10, 90);
    fakeApproval();
    Queue::fake([RunBackup::class]);
    $connection = Connection::factory()->reauthorizationRequired()->create([
        'provider_user_id' => '4821',
        'schedule' => BackupSchedule::EveryTwoWeeks,
        'schedule_time' => '08:30',
        'retention_keep_last' => 3,
        'retention_max_age_days' => null,
    ]);

    app(DevicePairing::class)->poll(pairingSession(['connection_id' => $connection->id]));

    expect($connection->refresh())
        ->schedule->toBe(BackupSchedule::EveryTwoWeeks)
        ->schedule_time->toBe('08:30')
        ->retention_keep_last->toBe(3)
        ->retention_max_age_days->toBeNull();
});
