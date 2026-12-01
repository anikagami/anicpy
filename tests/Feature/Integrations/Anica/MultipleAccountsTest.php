<?php

use App\Backup\BackupService;
use App\Enums\BackupRunStatus;
use App\Enums\BackupTrigger;
use App\Enums\ConnectionStatus;
use App\Enums\DeviceAuthorizationState;
use App\Integrations\Pairing\ConnectionDisconnector;
use App\Integrations\Pairing\DevicePairing;
use App\Jobs\RunBackup;
use App\Models\Connection;
use App\Models\DeviceAuthorization;
use App\Models\ProviderConfiguration;
use App\Models\Snapshot;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AnicaFixtures;

beforeEach(function () {
    config()->set('integrations.anica.issuer_url', 'https://issuer.configured.test');
    config()->set('integrations.anica.api_url', 'https://api.configured.test/v9');
    Storage::fake('backups');
});

/**
 * Fake Anica for two accounts, akira and bao, who have both watched anime 1 but to a different point.
 *
 * Every answer is decided by whose device code, refresh token or access token the request carries, so a request
 * that carried the wrong account's credentials would get the wrong account's profile or list. A renewal issues
 * a new pair that still names its account.
 */
function fakeAnicaAccountsAkiraAndBao(): void
{
    $accounts = [
        'akira' => ['id' => 1, 'watched' => 3],
        'bao' => ['id' => 2, 'watched' => 5],
    ];
    $accountOf = fn (string $credential): array => $accounts[collect(array_keys($accounts))->first(fn (string $name) => str_contains($credential, $name))]
        + ['name' => collect(array_keys($accounts))->first(fn (string $name) => str_contains($credential, $name))];
    $bearerOf = fn (Request $request): string => substr($request->header('Authorization')[0], strlen('Bearer '));

    Http::preventStrayRequests();
    Http::fake([
        'issuer.configured.test/oauth2/token' => function (Request $request) use ($accountOf) {
            $data = $request->data();
            $renewing = $data['grant_type'] === 'refresh_token';
            $account = $accountOf($renewing ? $data['refresh_token'] : $data['device_code']);

            return Http::response(AnicaFixtures::tokens([
                'access_token' => "access-token-of-{$account['name']}".($renewing ? '-renewed' : ''),
                'refresh_token' => "refresh-token-of-{$account['name']}".($renewing ? '-renewed' : ''),
            ]));
        },
        'api.configured.test/v9/me' => function (Request $request) use ($accountOf, $bearerOf) {
            $account = $accountOf($bearerOf($request));

            return Http::response(['data' => ['id' => $account['id'], 'username' => $account['name']]]);
        },
        'api.configured.test/v9/me/animelist*' => function (Request $request) use ($accountOf, $bearerOf) {
            $account = $accountOf($bearerOf($request));

            return Http::response(AnicaFixtures::listResponse([AnicaFixtures::entryFor(1, [
                'watched_episodes' => $account['watched'],
                'watched_episode_numbers' => range(1, $account['watched']),
            ])]));
        },
    ]);
}

/**
 * Approve the pairing request that carries this device code, as the account that approved it, or as the
 * reconnection of the connection given.
 */
function approveAnicaDeviceCode(string $deviceCode, ?Connection $reconnecting = null): Connection
{
    $session = DeviceAuthorization::factory()
        ->for(ProviderConfiguration::query()->where('provider', 'anica')->sole())
        ->create(['device_code' => $deviceCode, 'connection_id' => $reconnecting?->id]);

    $progress = app(DevicePairing::class)->poll($session);

    expect($progress->state)->toBe(DeviceAuthorizationState::Completed);

    return $progress->connection;
}

/**
 * Pair akira and bao one after the other, the way two administrators' devices would, without running their first
 * backups, so that a test decides when each account is backed up.
 *
 * @return array{Connection, Connection}
 */
function pairAkiraAndBao(): array
{
    fakeAnicaAccountsAkiraAndBao();
    Queue::fake([RunBackup::class]);

    return [approveAnicaDeviceCode('device-code-of-akira'), approveAnicaDeviceCode('device-code-of-bao')];
}

test('two Anica accounts share one provider configuration and each keeps its own credentials', function () {
    [$akira, $bao] = pairAkiraAndBao();

    expect(ProviderConfiguration::query()->where('provider', 'anica')->count())->toBe(1)
        ->and(DeviceAuthorization::query()->pluck('provider_configuration_id')->unique()->all())
        ->toBe([ProviderConfiguration::query()->where('provider', 'anica')->sole()->id])
        ->and($akira->provider_user_id)->toBe('1')
        ->and($bao->provider_user_id)->toBe('2')
        ->and($akira->credential->is($bao->credential))->toBeFalse()
        ->and($akira->credential->token)->toBe('access-token-of-akira')
        ->and($akira->credential->refresh_token)->toBe('refresh-token-of-akira')
        ->and($bao->credential->token)->toBe('access-token-of-bao')
        ->and($bao->credential->refresh_token)->toBe('refresh-token-of-bao');
});

test('each account backs up its own progress for the same anime with its own token', function () {
    [$akira, $bao] = pairAkiraAndBao();

    $akiraRun = app(BackupService::class)->run($akira, BackupTrigger::Manual);
    $baoRun = app(BackupService::class)->run($bao, BackupTrigger::Manual);

    expect($akiraRun->status)->toBe(BackupRunStatus::Completed)
        ->and($baoRun->status)->toBe(BackupRunStatus::Completed)
        ->and($akira->refresh()->ensureList()->currentVersion->entries()->sole()->field('episodes_watched'))->toBe(3)
        ->and($bao->refresh()->ensureList()->currentVersion->entries()->sole()->field('episodes_watched'))->toBe(5)
        ->and(Snapshot::where('connection_id', $akira->id)->sole()->path)->toStartWith("anica/{$akira->uuid}/")
        ->and(Snapshot::where('connection_id', $bao->id)->sole()->path)->toStartWith("anica/{$bao->uuid}/")
        ->and(Http::recorded(fn (Request $request) => str_contains($request->url(), '/me/animelist'))
            ->map(fn (array $pair) => $pair[0]->header('Authorization')[0])->values()->all())
        ->toBe(['Bearer access-token-of-akira', 'Bearer access-token-of-bao']);
});

test('renewing one account\'s credentials leaves the other account\'s untouched', function () {
    [$akira, $bao] = pairAkiraAndBao();
    $baoBefore = $bao->credential->only(['token', 'refresh_token', 'expires_at']);
    $this->travel(7)->days();

    $run = app(BackupService::class)->run($akira, BackupTrigger::Scheduled);

    $renewals = Http::recorded(fn (Request $request) => ($request->data()['grant_type'] ?? null) === 'refresh_token')
        ->map(fn (array $pair) => $pair[0]->data()['refresh_token'])->values()->all();

    expect($run->status)->toBe(BackupRunStatus::Completed)
        ->and($renewals)->toBe(['refresh-token-of-akira'])
        ->and($akira->refresh()->credential->token)->toBe('access-token-of-akira-renewed')
        ->and($akira->credential->refresh_token)->toBe('refresh-token-of-akira-renewed')
        ->and($bao->refresh()->credential->only(['token', 'refresh_token', 'expires_at']))->toEqual($baoBefore);
    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/me/animelist')
        && $request->header('Authorization') === ['Bearer access-token-of-akira-renewed']);
});

test('disconnecting and reconnecting one account leaves the other account\'s credentials and schedule alone', function () {
    [$akira, $bao] = pairAkiraAndBao();
    app(BackupService::class)->run($akira, BackupTrigger::Manual);
    app(BackupService::class)->run($bao, BackupTrigger::Manual);
    $akiraVersion = $akira->refresh()->ensureList()->current_version_id;
    $baoBefore = $bao->refresh()->only(['status', 'next_backup_at']) + $bao->ensureList()->only(['current_version_id']) + $bao->credential->only(['token', 'refresh_token']);

    app(ConnectionDisconnector::class)->disconnect($akira);

    expect($akira->refresh()->status)->toBe(ConnectionStatus::Disconnected)
        ->and($akira->credential)->toBeNull()
        ->and($akira->ensureList()->current_version_id)->toBe($akiraVersion)
        ->and(ProviderConfiguration::query()->where('provider', 'anica')->count())->toBe(1)
        ->and($bao->refresh()->only(['status', 'next_backup_at']) + $bao->ensureList()->only(['current_version_id']) + $bao->credential->only(['token', 'refresh_token']))->toEqual($baoBefore);

    $reconnected = approveAnicaDeviceCode('device-code-of-akira', $akira);

    expect($reconnected->is($akira))->toBeTrue()
        ->and($akira->refresh()->status)->toBe(ConnectionStatus::Connected)
        ->and($akira->credential->token)->toBe('access-token-of-akira')
        ->and($akira->ensureList()->current_version_id)->toBe($akiraVersion)
        ->and($akira->next_backup_at)->not->toBeNull()
        ->and(Connection::query()->count())->toBe(2)
        ->and($bao->refresh()->only(['status', 'next_backup_at']) + $bao->ensureList()->only(['current_version_id']) + $bao->credential->only(['token', 'refresh_token']))->toEqual($baoBefore);
});
