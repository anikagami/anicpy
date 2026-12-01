<?php

use App\Backup\BackupService;
use App\Backup\ListVersionReader;
use App\Backup\SnapshotReader;
use App\Enums\BackupRunStatus;
use App\Enums\BackupTrigger;
use App\Enums\ConnectionStatus;
use App\Enums\DeviceAuthorizationState;
use App\Integrations\Pairing\DevicePairing;
use App\Models\Connection;
use App\Models\Credential;
use App\Models\DeviceAuthorization;
use App\Models\ProviderConfiguration;
use App\Models\Snapshot;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AnicaFixtures;
use Tests\Support\ApplicationKey;

beforeEach(function () {
    config()->set('integrations.anica.issuer_url', 'https://issuer.configured.test');
    config()->set('integrations.anica.api_url', 'https://api.configured.test/v9');
    Storage::fake('backups');
});

/**
 * Back up an Anica account once, which sends one request, then lose the application key, so that its stored
 * credentials cannot be read.
 */
function accountBackedUpBeforeTheApplicationKeyWasLost(): Connection
{
    Http::preventStrayRequests();
    Http::fake(['api.configured.test/v9/me/animelist*' => Http::response(AnicaFixtures::listResponse([AnicaFixtures::entryFor(1)]))]);
    $connection = Connection::factory()->create(['provider' => 'anica']);
    Credential::factory()->for($connection)->create(['token' => 'access-token', 'refresh_token' => 'refresh-token']);
    app(BackupService::class)->run($connection, BackupTrigger::Scheduled);

    ApplicationKey::lose();

    return $connection->refresh();
}

test('credentials that cannot be decrypted require reauthorization without contacting Anica', function () {
    $connection = accountBackedUpBeforeTheApplicationKeyWasLost();

    $run = app(BackupService::class)->run($connection, BackupTrigger::Scheduled);

    expect($run->status)->toBe(BackupRunStatus::Failed)
        ->and($run->error)->toContain('Authorize the account again')
        ->and($connection->refresh()->status)->toBe(ConnectionStatus::ReauthorizationRequired);
    Http::assertSentCount(1);
});

test('the archives and the list stay readable after the application key was lost', function () {
    $connection = accountBackedUpBeforeTheApplicationKeyWasLost();
    $snapshot = Snapshot::sole();
    app(BackupService::class)->run($connection, BackupTrigger::Scheduled);

    expect(app(SnapshotReader::class)->list($snapshot)->contentHash)->toBe($snapshot->content_hash)
        ->and(app(ListVersionReader::class)->read($connection->refresh()->ensureList()->currentVersion)->contentHash)->toBe($snapshot->content_hash)
        ->and(Snapshot::count())->toBe(1);

    $this->actingAs(User::factory()->create());
    $download = $this->get(route('snapshots.download.json', $snapshot))->assertOk();
    $this->get(route('connections.index'))->assertOk();

    expect(json_decode($download->getContent(), true)['animelist'])->toHaveCount(1);
});

test('authorizing the account again after the application key was lost restores its backups', function () {
    $connection = accountBackedUpBeforeTheApplicationKeyWasLost();
    app(BackupService::class)->run($connection, BackupTrigger::Scheduled);
    Http::fake([
        'issuer.configured.test/oauth2/token' => Http::response(AnicaFixtures::tokens(['access_token' => 'new-access-token', 'refresh_token' => 'new-refresh-token'])),
        'api.configured.test/v9/me' => Http::response(['data' => ['id' => (int) $connection->provider_user_id, 'username' => $connection->username]]),
        'api.configured.test/v9/me/animelist*' => Http::response(AnicaFixtures::listResponse([AnicaFixtures::entryFor(1)])),
    ]);
    $session = DeviceAuthorization::factory()
        ->for(ProviderConfiguration::query()->where('provider', 'anica')->sole())
        ->create(['connection_id' => $connection->id]);

    $progress = app(DevicePairing::class)->poll($session);
    $run = app(BackupService::class)->run($connection->refresh(), BackupTrigger::Manual);

    expect($progress->state)->toBe(DeviceAuthorizationState::Completed)
        ->and($connection->refresh()->status)->toBe(ConnectionStatus::Connected)
        ->and($connection->credential->token)->toBe('new-access-token')
        ->and($run->status)->toBe(BackupRunStatus::Completed)
        ->and($run->snapshot_id)->toBeNull()
        ->and(Snapshot::count())->toBe(1);
    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/me/animelist')
        && $request->header('Authorization') === ['Bearer new-access-token']);
});
