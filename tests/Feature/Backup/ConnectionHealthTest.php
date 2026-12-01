<?php

use App\Backup\ConnectionHealth;
use App\Models\BackupRun;
use App\Models\Connection;

/**
 * Get the connection as the screens load it, with its most recent run.
 */
function assessed(Connection $connection): ConnectionHealth
{
    return ConnectionHealth::of(Connection::query()->with('latestRuns')->findOrFail($connection->id));
}

test('a connection that backed up and whose latest run completed is healthy', function () {
    $connection = Connection::factory()->create(['last_synced_at' => now()]);
    BackupRun::factory()->for($connection)->completed()->create();

    $health = assessed($connection);

    expect($health->label)->toBe('Healthy')
        ->and($health->color)->toBe('green')
        ->and($health->needsAttention)->toBeFalse()
        ->and($health->detail)->toBeNull();
});

test('a connection that has not backed up yet is waiting for its first backup', function () {
    expect(assessed(Connection::factory()->create())->label)->toBe('Waiting for first backup');
});

test('an account that must be authorized again needs attention and says how to fix it', function () {
    $health = assessed(Connection::factory()->reauthorizationRequired()->create());

    expect($health->label)->toBe('Needs reauthorization')
        ->and($health->needsAttention)->toBeTrue()
        ->and($health->detail)->toContain('Reconnect the account');
});

test('a disconnected account is stopped but needs no attention', function () {
    $health = assessed(Connection::factory()->disconnected()->create());

    expect($health->label)->toBe('Disconnected')
        ->and($health->needsAttention)->toBeFalse()
        ->and($health->detail)->toContain('Backups already stored are kept');
});

test('a failed latest run needs attention and carries its error', function () {
    $connection = Connection::factory()->create(['last_synced_at' => now()->subDay()]);
    BackupRun::factory()->for($connection)->completed()->create(['started_at' => now()->subDay()]);
    BackupRun::factory()->for($connection)->failed('Anica could not be reached.')->create(['started_at' => now()->subMinute()]);

    $health = assessed($connection);

    expect($health->label)->toBe('Last backup failed')
        ->and($health->color)->toBe('red')
        ->and($health->needsAttention)->toBeTrue()
        ->and($health->detail)->toBe('Anica could not be reached.');
});

test('a failure that a later run recovered from is not shown', function () {
    $connection = Connection::factory()->create(['last_synced_at' => now()]);
    BackupRun::factory()->for($connection)->failed()->create(['started_at' => now()->subHour()]);
    BackupRun::factory()->for($connection)->completed()->create(['started_at' => now()->subMinute()]);

    expect(assessed($connection)->label)->toBe('Healthy');
});

test('a run that is still running shows the account as backing up', function () {
    $connection = Connection::factory()->create(['last_synced_at' => now()->subDay()]);
    BackupRun::factory()->for($connection)->create(['started_at' => now()->subMinute()]);

    expect(assessed($connection)->label)->toBe('Backing up');
});

test('a run that never finished does not keep the account looking busy', function () {
    $connection = Connection::factory()->create(['last_synced_at' => now()->subDay()]);
    BackupRun::factory()->for($connection)->create(['started_at' => now()->subMinutes(ConnectionHealth::RUNNING_GRACE_MINUTES + 1)]);

    expect(assessed($connection)->label)->toBe('Healthy');
});
