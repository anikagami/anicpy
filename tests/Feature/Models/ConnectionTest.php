<?php

use App\Enums\BackupSchedule;
use App\Enums\ConnectionStatus;
use App\Models\Connection;
use App\Models\ProviderConfiguration;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

test('a connection gets its own UUID and is routed by it', function () {
    $connection = Connection::factory()->create();

    expect(Str::isUuid($connection->uuid))->toBeTrue()
        ->and($connection->getRouteKeyName())->toBe('uuid')
        ->and(Connection::factory()->create()->uuid)->not->toBe($connection->uuid);
});

test('a new connection is connected, backed up weekly and keeps every snapshot', function () {
    $connection = Connection::query()->create([
        'provider' => 'anica',
        'provider_user_id' => '42',
        'username' => 'watcher',
        'schedule_time' => '09:45',
    ]);

    expect($connection->status)->toBe(ConnectionStatus::Connected)
        ->and($connection->schedule)->toBe(BackupSchedule::Weekly)
        ->and($connection->retention_keep_last)->toBeNull()
        ->and($connection->retention_max_age_days)->toBeNull()
        ->and($connection->next_backup_at)->toBeNull()
        ->and($connection->ensureList()->current_version_id)->toBeNull()
        ->and($connection->ensureList()->previous_version_id)->toBeNull();
});

test('an account can be connected only once per provider', function () {
    Connection::factory()->create(['provider' => 'anica', 'provider_user_id' => '42']);

    expect(fn () => Connection::factory()->create(['provider' => 'anica', 'provider_user_id' => '42']))
        ->toThrow(UniqueConstraintViolationException::class);
});

test('the same external user ID can exist under different providers', function () {
    Connection::factory()->create(['provider' => 'anica', 'provider_user_id' => '42']);
    Connection::factory()->create(['provider' => 'mock', 'provider_user_id' => '42']);

    expect(Connection::query()->where('provider_user_id', '42')->count())->toBe(2);
});

test('connections of one provider share its configuration', function () {
    $configuration = ProviderConfiguration::factory()->create(['provider' => 'example']);
    $first = Connection::factory()->create(['provider' => 'example']);
    $second = Connection::factory()->create(['provider' => 'example']);
    $withoutConfiguration = Connection::factory()->create(['provider' => 'pat-provider']);

    expect($first->providerConfiguration->is($configuration))->toBeTrue()
        ->and($second->providerConfiguration->is($configuration))->toBeTrue()
        ->and($withoutConfiguration->providerConfiguration)->toBeNull()
        ->and($configuration->connections)->toHaveCount(2);
});

test('factory states mark a connection for reauthorization or as disconnected', function () {
    expect(Connection::factory()->reauthorizationRequired()->create()->status)->toBe(ConnectionStatus::ReauthorizationRequired)
        ->and(Connection::factory()->disconnected()->create()->status)->toBe(ConnectionStatus::Disconnected);
});
