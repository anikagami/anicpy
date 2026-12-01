<?php

use App\Enums\ConnectionStatus;
use App\Enums\DeviceAuthorizationState;
use App\Integrations\Pairing\ConnectionDisconnector;
use App\Models\BackupRun;
use App\Models\Connection;
use App\Models\Credential;
use App\Models\DeviceAuthorization;
use App\Models\ListEntry;
use App\Models\ListVersion;
use App\Models\Snapshot;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

test('disconnecting removes the credentials and stops the connection from being scheduled', function () {
    Http::preventStrayRequests();
    $connection = Connection::factory()->create(['next_backup_at' => now()->addHour()]);
    Credential::factory()->for($connection)->create();

    app(ConnectionDisconnector::class)->disconnect($connection);

    $connection->refresh();
    expect($connection->status)->toBe(ConnectionStatus::Disconnected)
        ->and($connection->next_backup_at)->toBeNull()
        ->and($connection->credential)->toBeNull()
        ->and(DB::table('credentials')->where('connection_id', $connection->id)->exists())->toBeFalse();
    Http::assertNothingSent();
});

test('disconnecting preserves the stored lists, snapshots and run history', function () {
    $connection = Connection::factory()->create();
    Credential::factory()->for($connection)->create();
    $version = ListVersion::factory()->for($connection)->create();
    $entry = ListEntry::factory()->for($version, 'version')->create();
    $snapshot = Snapshot::factory()->for($connection)->create();
    $run = BackupRun::factory()->for($connection)->create(['snapshot_id' => $snapshot->id]);
    $connection->ensureList()->update(['current_version_id' => $version->id]);
    $connection->update(['last_synced_at' => now()->subDay()]);

    app(ConnectionDisconnector::class)->disconnect($connection);

    $connection->refresh();
    $this->assertModelExists($version);
    $this->assertModelExists($entry);
    $this->assertModelExists($snapshot);
    $this->assertModelExists($run);
    expect($connection->ensureList()->current_version_id)->toBe($version->id)
        ->and($connection->last_synced_at)->not->toBeNull()
        ->and($run->fresh()->snapshot_id)->toBe($snapshot->id);
});

test('disconnecting discards a pending reconnect and leaves other connections alone', function () {
    $connection = Connection::factory()->reauthorizationRequired()->create();
    $other = Connection::factory()->create(['next_backup_at' => now()->addHour()]);
    Credential::factory()->for($other)->create();
    $pendingReconnect = DeviceAuthorization::factory()->create(['connection_id' => $connection->id]);
    $otherReconnect = DeviceAuthorization::factory()->create(['connection_id' => $other->id]);
    $completed = DeviceAuthorization::factory()->completed()->create(['connection_id' => $connection->id]);

    app(ConnectionDisconnector::class)->disconnect($connection);

    $this->assertModelMissing($pendingReconnect);
    $this->assertModelExists($otherReconnect);
    $this->assertModelExists($completed);
    expect($completed->fresh()->state)->toBe(DeviceAuthorizationState::Completed)
        ->and($other->fresh()->status)->toBe(ConnectionStatus::Connected)
        ->and($other->fresh()->next_backup_at)->not->toBeNull()
        ->and($other->fresh()->credential)->not->toBeNull();
});

test('disconnecting an account that is already disconnected changes nothing further', function () {
    $connection = Connection::factory()->disconnected()->create();

    app(ConnectionDisconnector::class)->disconnect($connection);

    expect($connection->fresh()->status)->toBe(ConnectionStatus::Disconnected);
});
