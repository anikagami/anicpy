<?php

use App\Backup\BackupLock;
use App\Backup\BackupService;
use App\Enums\BackupRunStatus;
use App\Enums\BackupTrigger;
use App\Enums\ConnectionStatus;
use App\Integrations\Exceptions\ProviderException;
use App\Integrations\Pairing\ConnectionDisconnector;
use App\Jobs\RunBackup;
use App\Models\BackupRun;
use App\Models\Snapshot;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CanonicalEntries;
use Tests\Support\ScriptedProvider;

/**
 * Put the backup on the database queue and let one worker take one job, as `queue:work` does.
 *
 * The worker runs inside the test process, so its memory limit is raised above what a whole suite uses, which a worker
 * would otherwise take for a leak and stop with exit code 12.
 */
function workOneQueuedBackup(): void
{
    test()->artisan('queue:work', ['connection' => 'database', '--once' => true, '--memory' => 1024, '--quiet' => true])->assertSuccessful();
}

test('backs up the connection with the trigger it was dispatched with', function (BackupTrigger $trigger) {
    Storage::fake('backups');
    $provider = ScriptedProvider::register();
    $provider->list = CanonicalEntries::populatedList();
    $connection = $provider->connection();

    RunBackup::dispatch($connection, $trigger);

    $run = BackupRun::sole();

    expect($run->connection_id)->toBe($connection->id)
        ->and($run->trigger)->toBe($trigger)
        ->and($run->status)->toBe(BackupRunStatus::Completed)
        ->and($run->snapshot_id)->toBe(Snapshot::sole()->id);
})->with([
    'manual' => BackupTrigger::Manual,
    'scheduled' => BackupTrigger::Scheduled,
]);

test('a backup by hand is skipped when the account was backed up less than 24 hours ago, and not otherwise', function (BackupTrigger $trigger, bool $limited, string $lastSynced, bool $runs) {
    Storage::fake('backups');
    $this->travelTo('2026-11-27 12:00:00');
    $provider = ScriptedProvider::register();
    $provider->list = CanonicalEntries::populatedList();
    $connection = $provider->connection(attributes: ['last_synced_at' => $lastSynced]);

    RunBackup::dispatch($connection, $trigger, $limited);

    expect(BackupRun::count())->toBe($runs ? 1 : 0)
        ->and($provider->tokensUsed)->toBe($runs ? ['token'] : []);
})->with([
    'limited and too soon' => [BackupTrigger::Manual, true, '2026-11-27 06:00:00', false],
    'limited and 24 hours later' => [BackupTrigger::Manual, true, '2026-11-26 12:00:00', true],
    'the first backup after pairing, which is not limited' => [BackupTrigger::Manual, false, '2026-11-27 06:00:00', true],
    'a scheduled backup, which is not limited' => [BackupTrigger::Scheduled, false, '2026-11-27 06:00:00', true],
]);

test('two requests by hand queued together are served once', function () {
    Storage::fake('backups');
    $provider = ScriptedProvider::register();
    $provider->list = CanonicalEntries::populatedList();
    $connection = $provider->connection();

    RunBackup::dispatch($connection, BackupTrigger::Manual, true);
    RunBackup::dispatch($connection, BackupTrigger::Manual, true);

    expect(BackupRun::count())->toBe(1)
        ->and($provider->tokensUsed)->toBe(['token']);
});

test('a failed backup pauses requests by hand for 5 minutes, not for 24 hours', function () {
    Storage::fake('backups');
    $this->travelTo('2026-11-27 12:00:00');
    $provider = ScriptedProvider::register();
    $provider->failure = new ProviderException('Anica could not be reached.');
    $connection = $provider->connection();

    RunBackup::dispatch($connection, BackupTrigger::Manual, true);
    $provider->failure = null;
    $provider->list = CanonicalEntries::populatedList();
    $this->travelTo('2026-11-27 12:04:59');
    RunBackup::dispatch($connection, BackupTrigger::Manual, true);
    $afterFourMinutes = BackupRun::count();
    $this->travelTo('2026-11-27 12:05:00');
    RunBackup::dispatch($connection, BackupTrigger::Manual, true);

    expect($afterFourMinutes)->toBe(1)
        ->and(BackupRun::orderBy('id')->pluck('status')->all())->toBe([BackupRunStatus::Failed, BackupRunStatus::Completed]);
});

test('makes no request and records no run for an account that is disconnected or must be authorized again', function (ConnectionStatus $status) {
    $provider = ScriptedProvider::register();
    $connection = $provider->connection(attributes: ['status' => $status]);

    RunBackup::dispatch($connection, BackupTrigger::Scheduled);

    expect($provider->tokensUsed)->toBe([])
        ->and(BackupRun::count())->toBe(0);
})->with([
    'disconnected' => ConnectionStatus::Disconnected,
    'reauthorization required' => ConnectionStatus::ReauthorizationRequired,
]);

test('skips an account that was disconnected after the job was queued', function () {
    $provider = ScriptedProvider::register();
    $connection = $provider->connection();
    $job = new RunBackup($connection, BackupTrigger::Manual);

    $connection->update(['status' => ConnectionStatus::Disconnected]);
    dispatch_sync($job);

    expect($provider->tokensUsed)->toBe([])
        ->and(BackupRun::count())->toBe(0);
});

test('waits its turn while another backup of the connection is running, then runs it', function () {
    Storage::fake('backups');
    $this->travelTo('2026-11-27 03:00:00');
    $provider = ScriptedProvider::register();
    $provider->list = CanonicalEntries::populatedList();
    $connection = $provider->connection();
    $lock = app(BackupLock::class)->for($connection);
    $lock->get();

    RunBackup::dispatch($connection, BackupTrigger::Scheduled)->onConnection('database');
    workOneQueuedBackup();

    expect(BackupRun::count())->toBe(0)
        ->and($provider->tokensUsed)->toBe([]);
    $this->assertDatabaseCount('jobs', 1);
    $this->assertDatabaseCount('failed_jobs', 0);

    $lock->release();
    $this->travelTo('2026-11-27 03:01:00');
    workOneQueuedBackup();

    expect(BackupRun::sole()->status)->toBe(BackupRunStatus::Completed)
        ->and(BackupRun::sole()->trigger)->toBe(BackupTrigger::Scheduled);
    $this->assertDatabaseCount('jobs', 0);
});

test('a backup waiting for its own account\'s running backup does not hold up another account', function () {
    Storage::fake('backups');
    $this->travelTo('2026-11-27 03:00:00');
    $provider = ScriptedProvider::register();
    $provider->list = CanonicalEntries::populatedList();
    $busy = $provider->connection('token-of-busy');
    $idle = $provider->connection('token-of-idle');
    $lock = app(BackupLock::class)->for($busy);
    $lock->get();

    RunBackup::dispatch($busy, BackupTrigger::Scheduled)->onConnection('database');
    RunBackup::dispatch($idle, BackupTrigger::Scheduled)->onConnection('database');
    workOneQueuedBackup();
    workOneQueuedBackup();

    expect(BackupRun::sole()->connection_id)->toBe($idle->id)
        ->and($provider->tokensUsed)->toBe(['token-of-idle']);
    $this->assertDatabaseCount('jobs', 1);

    $lock->release();
    $this->travelTo('2026-11-27 03:01:00');
    workOneQueuedBackup();

    expect(BackupRun::where('connection_id', $busy->id)->sole()->status)->toBe(BackupRunStatus::Completed)
        ->and($provider->tokensUsed)->toBe(['token-of-idle', 'token-of-busy'])
        ->and(Storage::disk('backups')->allFiles())->toHaveCount(2)
        ->and(Snapshot::where('connection_id', $busy->id)->sole()->path)->toStartWith("scripted/{$busy->uuid}/")
        ->and(Snapshot::where('connection_id', $idle->id)->sole()->path)->toStartWith("scripted/{$idle->uuid}/");
    $this->assertDatabaseCount('jobs', 0);
    $this->assertDatabaseCount('failed_jobs', 0);
});

test('disconnecting one account while backups of two are queued stops only that account\'s work', function () {
    Storage::fake('backups');
    $this->travelTo('2026-11-27 03:00:00');
    $provider = ScriptedProvider::register();
    $provider->list = CanonicalEntries::populatedList();
    $leaving = $provider->connection('token-of-leaving');
    $staying = $provider->connection('token-of-staying');
    app(BackupService::class)->run($leaving, BackupTrigger::Manual);
    $provider->tokensUsed = [];
    $archived = Snapshot::where('connection_id', $leaving->id)->sole();
    $this->travelTo('2026-11-28 03:00:00');
    RunBackup::dispatch($leaving, BackupTrigger::Scheduled)->onConnection('database');
    RunBackup::dispatch($staying, BackupTrigger::Scheduled)->onConnection('database');

    app(ConnectionDisconnector::class)->disconnect($leaving);
    workOneQueuedBackup();
    workOneQueuedBackup();

    expect($provider->tokensUsed)->toBe(['token-of-staying'])
        ->and(BackupRun::where('connection_id', $leaving->id)->count())->toBe(1)
        ->and(BackupRun::where('connection_id', $staying->id)->sole()->status)->toBe(BackupRunStatus::Completed)
        ->and($leaving->refresh()->status)->toBe(ConnectionStatus::Disconnected)
        ->and($leaving->ensureList()->currentVersion->version_number)->toBe(1)
        ->and(Storage::disk('backups')->exists($archived->path))->toBeTrue()
        ->and(Storage::disk('backups')->allFiles())->toHaveCount(2)
        ->and(Snapshot::where('connection_id', $staying->id)->sole()->path)->toStartWith("scripted/{$staying->uuid}/");
    $this->assertDatabaseCount('jobs', 0);
    $this->assertDatabaseCount('failed_jobs', 0);
});

test('records a failed backup once and does not queue a retry', function () {
    Storage::fake('backups');
    $provider = ScriptedProvider::register();
    $provider->failure = new ProviderException('Anica could not be reached.');
    $connection = $provider->connection();

    RunBackup::dispatch($connection, BackupTrigger::Scheduled)->onConnection('database');
    workOneQueuedBackup();

    $run = BackupRun::sole();

    expect($run->status)->toBe(BackupRunStatus::Failed)
        ->and($run->error)->toBe('Anica could not be reached.')
        ->and($provider->tokensUsed)->toBe(['token']);
    $this->assertDatabaseCount('jobs', 0);
    $this->assertDatabaseCount('failed_jobs', 0);
});

test('is discarded without failing when its connection no longer exists', function () {
    $provider = ScriptedProvider::register();
    $connection = $provider->connection();

    RunBackup::dispatch($connection, BackupTrigger::Manual)->onConnection('database');
    $connection->delete();
    workOneQueuedBackup();

    expect($provider->tokensUsed)->toBe([])
        ->and(BackupRun::count())->toBe(0);
    $this->assertDatabaseCount('jobs', 0);
    $this->assertDatabaseCount('failed_jobs', 0);
});
