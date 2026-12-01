<?php

use App\Enums\BackupRunStatus;
use App\Enums\BackupSchedule;
use App\Enums\BackupTrigger;
use App\Enums\ConnectionStatus;
use App\Jobs\RunBackup;
use App\Models\BackupRun;
use App\Models\Connection;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CanonicalEntries;
use Tests\Support\ScriptedProvider;

test('queues a manual backup for every connected account', function () {
    Queue::fake([RunBackup::class]);
    $manual = Connection::factory()->create(['schedule' => BackupSchedule::Manual]);
    $scheduled = Connection::factory()->create();
    $disconnected = Connection::factory()->disconnected()->create();
    $flagged = Connection::factory()->reauthorizationRequired()->create();

    $this->artisan('backup:run')
        ->expectsOutputToContain('Queued 2 backups.')
        ->assertSuccessful();

    Queue::assertPushed(RunBackup::class, 2);
    Queue::assertPushed(RunBackup::class, fn (RunBackup $job) => $job->account->is($manual) && $job->trigger === BackupTrigger::Manual);
    Queue::assertPushed(RunBackup::class, fn (RunBackup $job) => $job->account->is($scheduled) && $job->trigger === BackupTrigger::Manual);
    Queue::assertNotPushed(RunBackup::class, fn (RunBackup $job) => $job->account->is($disconnected) || $job->account->is($flagged));
});

test('queues a backup for the connection with the given UUID only', function () {
    Queue::fake([RunBackup::class]);
    $chosen = Connection::factory()->create(['username' => 'akira']);
    Connection::factory()->create();

    $this->artisan('backup:run', ['--connection' => $chosen->uuid])
        ->expectsOutputToContain('Queued a backup of akira.')
        ->assertSuccessful();

    Queue::assertPushed(RunBackup::class, 1);
    Queue::assertPushed(RunBackup::class, fn (RunBackup $job) => $job->account->is($chosen) && $job->trigger === BackupTrigger::Manual && $job->limited);
});

test('refuses to queue a backup for an account that was backed up less than 24 hours ago', function () {
    $this->travelTo('2026-11-27 12:00:00');
    Queue::fake([RunBackup::class]);
    $connection = Connection::factory()->create(['username' => 'akira', 'last_synced_at' => '2026-11-27 06:00:00']);

    $this->artisan('backup:run', ['--connection' => $connection->uuid])
        ->expectsOutputToContain('Backups of akira by hand are limited to one every 24 hours. The next one is available at Nov 28, 2026 06:00 UTC.')
        ->assertFailed();

    Queue::assertNothingPushed();
});

test('refuses to queue a backup for an account whose last backup failed less than 5 minutes ago', function () {
    $this->travelTo('2026-11-27 12:00:00');
    Queue::fake([RunBackup::class]);
    $connection = Connection::factory()->create(['username' => 'akira', 'last_synced_at' => null]);
    BackupRun::factory()->for($connection)->failed()->create(['started_at' => '2026-11-27 11:58:00', 'finished_at' => '2026-11-27 11:58:00']);

    $this->artisan('backup:run', ['--connection' => $connection->uuid])
        ->expectsOutputToContain('The last backup of akira failed. Backups by hand are paused for 5 minutes after a failure, so the next one is available at Nov 27, 2026 12:03 UTC.')
        ->assertFailed();

    Queue::assertNothingPushed();
});

test('skips the accounts that were backed up recently or just failed when it queues every account', function () {
    $this->travelTo('2026-11-27 12:00:00');
    Queue::fake([RunBackup::class]);
    $recent = Connection::factory()->create(['last_synced_at' => '2026-11-27 06:00:00']);
    $old = Connection::factory()->create(['last_synced_at' => '2026-11-26 11:00:00']);
    $never = Connection::factory()->create(['last_synced_at' => null]);
    $failedJustNow = Connection::factory()->create(['last_synced_at' => null]);
    BackupRun::factory()->for($failedJustNow)->failed()->create(['started_at' => '2026-11-27 11:58:00', 'finished_at' => '2026-11-27 11:58:00']);
    $failedEarlier = Connection::factory()->create(['last_synced_at' => null]);
    BackupRun::factory()->for($failedEarlier)->failed()->create(['started_at' => '2026-11-27 11:54:00', 'finished_at' => '2026-11-27 11:54:00']);

    $this->artisan('backup:run')
        ->expectsOutputToContain('Queued 3 backups.')
        ->expectsOutputToContain('Skipped 2 accounts: backed up less than 24 hours ago, or the last backup failed less than 5 minutes ago.')
        ->assertSuccessful();

    Queue::assertPushed(RunBackup::class, 3);
    Queue::assertNotPushed(RunBackup::class, fn (RunBackup $job) => $job->account->is($recent) || $job->account->is($failedJustNow));
    Queue::assertPushed(RunBackup::class, fn (RunBackup $job) => $job->account->is($old));
    Queue::assertPushed(RunBackup::class, fn (RunBackup $job) => $job->account->is($never));
    Queue::assertPushed(RunBackup::class, fn (RunBackup $job) => $job->account->is($failedEarlier));
});

test('refuses to queue a backup for an unknown connection', function () {
    Queue::fake([RunBackup::class]);

    $this->artisan('backup:run', ['--connection' => 'f5a1e7d0-8d1c-4f3e-9d6a-2f6f3a2b9c11'])
        ->expectsOutputToContain('There is no connection with the UUID f5a1e7d0-8d1c-4f3e-9d6a-2f6f3a2b9c11.')
        ->assertFailed();

    Queue::assertNothingPushed();
});

test('refuses to queue a backup for an account that is not connected', function (ConnectionStatus $status, string $reason) {
    Queue::fake([RunBackup::class]);
    $connection = Connection::factory()->create(['username' => 'akira', 'status' => $status]);

    $this->artisan('backup:run', ['--connection' => $connection->uuid])
        ->expectsOutputToContain("akira cannot be backed up: the account is {$reason}.")
        ->assertFailed();

    Queue::assertNothingPushed();
})->with([
    'disconnected' => [ConnectionStatus::Disconnected, 'disconnected'],
    'reauthorization required' => [ConnectionStatus::ReauthorizationRequired, 'waiting to be authorized again'],
]);

test('queues a scheduled backup only for the accounts that are due', function () {
    $this->travelTo('2026-11-27 03:00:30');
    Queue::fake([RunBackup::class]);
    $due = Connection::factory()->create(['next_backup_at' => '2026-11-27 03:00:00']);
    $notDue = Connection::factory()->create(['next_backup_at' => '2026-11-28 03:00:00']);

    $this->artisan('backup:run', ['--due' => true])
        ->expectsOutputToContain('Queued 1 due backup.')
        ->assertSuccessful();

    Queue::assertPushed(RunBackup::class, 1);
    Queue::assertPushed(RunBackup::class, fn (RunBackup $job) => $job->account->is($due) && $job->trigger === BackupTrigger::Scheduled);
    expect($due->refresh()->next_backup_at->toDateTimeString())->toBe('2026-12-04 03:00:00')
        ->and($notDue->refresh()->next_backup_at->toDateTimeString())->toBe('2026-11-28 03:00:00');
});

test('says so when no account is due', function () {
    Queue::fake([RunBackup::class]);
    Connection::factory()->create(['next_backup_at' => '2999-01-01 00:00:00']);

    $this->artisan('backup:run', ['--due' => true])
        ->expectsOutputToContain('No due backups to queue.')
        ->assertSuccessful();

    Queue::assertNothingPushed();
});

test('refuses to combine --due with --connection', function () {
    Queue::fake([RunBackup::class]);
    $connection = Connection::factory()->create();

    $this->artisan('backup:run', ['--due' => true, '--connection' => $connection->uuid])
        ->expectsOutputToContain('Choose either --due or --connection, not both.')
        ->assertFailed();

    Queue::assertNothingPushed();
});

test('backs up through the same rules as every other request once the queue runs', function () {
    Storage::fake('backups');
    $provider = ScriptedProvider::register();
    $provider->list = CanonicalEntries::populatedList();
    $connection = $provider->connection();

    $this->artisan('backup:run', ['--connection' => $connection->uuid])->assertSuccessful();

    $run = BackupRun::sole();
    expect($run->connection_id)->toBe($connection->id)
        ->and($run->trigger)->toBe(BackupTrigger::Manual)
        ->and($run->status)->toBe(BackupRunStatus::Completed)
        ->and($provider->tokensUsed)->toBe(['token']);
});
