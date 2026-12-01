<?php

use App\Backup\BackupService;
use App\Backup\SnapshotPruner;
use App\Backup\SnapshotReader;
use App\Enums\BackupRunStatus;
use App\Enums\BackupTrigger;
use App\Models\Connection;
use App\Models\Credential;
use App\Models\Snapshot;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\AnicaFixtures;
use Tests\Support\CanonicalEntries;
use Tests\Support\ScriptedProvider;

beforeEach(function () {
    config()->set('integrations.anica.api_url', 'https://api.configured.test/v9');
    Storage::fake('backups');
});

/**
 * Create an Anica account and a mock provider's account that has the same external user ID, 42.
 *
 * The mock provider has its own payload: other anime, and provider data that Anica does not have.
 *
 * @return array{Connection, Connection, ScriptedProvider}
 */
function anicaAndMockAccountsSharingUserId(): array
{
    Http::preventStrayRequests();
    Http::fake(['api.configured.test/v9/me/animelist*' => Http::response(AnicaFixtures::listResponse([AnicaFixtures::entryFor(7, ['status' => 'completed'])]))]);
    $anica = Connection::factory()->create(['provider' => 'anica', 'provider_user_id' => '42', 'username' => 'akira']);
    Credential::factory()->for($anica)->create(['token' => 'anica-token']);

    $mock = ScriptedProvider::register('mock');
    $mock->list = CanonicalEntries::animeListOf([
        ['providerMediaId' => '1', 'title' => 'Mock One', 'watchedEpisodeNumbers' => [1, 2, 3], 'reminder' => null],
        ['providerMediaId' => '2', 'title' => 'Mock Two', 'watchedEpisodeNumbers' => [], 'reminder' => null],
    ]);

    return [$anica, $mock->connection('mock-token', ['provider_user_id' => '42', 'username' => 'akira']), $mock];
}

test('accounts of two providers that share an external user ID back up independently through the shared engine', function () {
    [$anica, $mock, $provider] = anicaAndMockAccountsSharingUserId();

    $anicaRun = app(BackupService::class)->run($anica, BackupTrigger::Manual);
    $mockRun = app(BackupService::class)->run($mock, BackupTrigger::Manual);

    $anicaSnapshot = Snapshot::where('connection_id', $anica->id)->sole();
    $mockSnapshot = Snapshot::where('connection_id', $mock->id)->sole();
    $anicaDocument = json_decode(app(SnapshotReader::class)->json($anicaSnapshot), true);
    $mockDocument = json_decode(app(SnapshotReader::class)->json($mockSnapshot), true);

    expect($anicaRun->status)->toBe(BackupRunStatus::Completed)
        ->and($mockRun->status)->toBe(BackupRunStatus::Completed)
        ->and(Connection::query()->where('provider_user_id', '42')->count())->toBe(2)
        ->and($anica->refresh()->ensureList()->currentVersion->entries()->pluck('provider_media_id')->all())->toBe(['7'])
        ->and($mock->refresh()->ensureList()->currentVersion->entries()->orderBy('provider_media_id')->pluck('provider_media_id')->all())->toBe(['1', '2'])
        ->and($anicaSnapshot->path)->toStartWith("anica/{$anica->uuid}/")
        ->and($mockSnapshot->path)->toStartWith("mock/{$mock->uuid}/")
        ->and([$anicaDocument['provider'], $anicaDocument['account_id'], $anicaDocument['backup_version']])->toBe(['anica', '42', 1])
        ->and([$mockDocument['provider'], $mockDocument['account_id'], $mockDocument['backup_version']])->toBe(['mock', '42', 1])
        ->and($mockDocument['animelist'][0]['watched_episode_numbers'])->toBe([1, 2, 3])
        ->and($provider->tokensUsed)->toBe(['mock-token']);
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => $request->header('Authorization') === ['Bearer anica-token']);
});

test('a change, retention and a deletion on one provider\'s account leave the other provider\'s account whole', function () {
    [$anica, $mock, $provider] = anicaAndMockAccountsSharingUserId();
    $this->actingAs(User::factory()->create());
    $service = app(BackupService::class);
    $service->run($anica, BackupTrigger::Scheduled);

    foreach ([1, 2, 3, 4] as $entries) {
        $this->travel(1)->day();
        $provider->list = CanonicalEntries::animeListOf(array_map(
            fn (int $id): array => ['providerMediaId' => (string) $id, 'title' => "Mock {$id}"],
            range(1, $entries),
        ));
        $service->run($mock, BackupTrigger::Scheduled);
        $unchanged = $service->run($anica, BackupTrigger::Scheduled);
    }

    expect($unchanged->status)->toBe(BackupRunStatus::Completed)
        ->and($unchanged->snapshot_id)->toBeNull()
        ->and($mock->refresh()->ensureList()->currentVersion->version_number)->toBe(4)
        ->and($anica->refresh()->ensureList()->currentVersion->version_number)->toBe(1);

    Livewire::test('pages::snapshots.compare', ['connection' => $mock->uuid, 'from' => '1', 'to' => '4'])
        ->assertSee('Version 1 to version 4')
        ->assertSee('Read from the snapshot files.')
        ->assertSeeInOrder(['Added', '(3)', 'Mock 2', 'Mock 3', 'Mock 4']);

    app(SnapshotPruner::class)->delete(Snapshot::where('connection_id', $mock->id)->where('version_number', 2)->sole());
    $mock->update(['retention_keep_last' => 1]);
    $pruned = app(SnapshotPruner::class)->prune($mock);

    expect($pruned)->toBe(1)
        ->and(Snapshot::where('connection_id', $mock->id)->orderBy('version_number')->pluck('version_number')->all())->toBe([3, 4])
        ->and(Snapshot::where('connection_id', $anica->id)->pluck('version_number')->all())->toBe([1])
        ->and(Storage::disk('backups')->allFiles())->toHaveCount(3)
        ->and(app(SnapshotReader::class)->list(Snapshot::where('connection_id', $anica->id)->sole())->contentHash)->toBe($anica->ensureList()->currentVersion->content_hash);

    Livewire::test('pages::snapshots.compare', ['connection' => $mock->uuid, 'from' => '3', 'to' => '4'])
        ->assertSee('Version 3 to version 4')
        ->assertSeeInOrder(['Added', '(1)', 'Mock 4']);
});
