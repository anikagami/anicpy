<?php

use App\Models\Connection;
use App\Models\ListVersion;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

test('a version gets a UUID, a creation time and no update time', function () {
    $version = ListVersion::factory()->create()->fresh();

    expect(Str::isUuid($version->uuid))->toBeTrue()
        ->and($version->created_at)->not->toBeNull()
        ->and($version->getAttributes())->not->toHaveKey('updated_at');
});

test('the change summary is stored as structured data', function () {
    $version = ListVersion::factory()->create([
        'change_summary' => ['added' => 2, 'removed' => 1, 'updated' => 3],
    ])->fresh();

    expect($version->change_summary)->toBe(['added' => 2, 'removed' => 1, 'updated' => 3]);
});

test('version numbers are unique per connection but reusable across connections', function () {
    $connection = Connection::factory()->create();
    ListVersion::factory()->for($connection)->create(['version_number' => 2]);

    ListVersion::factory()->for(Connection::factory())->create(['version_number' => 2]);

    expect(fn () => ListVersion::factory()->for($connection)->create(['version_number' => 2]))
        ->toThrow(UniqueConstraintViolationException::class);
});

test('a connection points at its current and previous versions', function () {
    $connection = Connection::factory()->create();
    $previous = ListVersion::factory()->for($connection)->create(['version_number' => 2]);
    $current = ListVersion::factory()->for($connection)->create(['version_number' => 3]);

    $connection->ensureList()->update([
        'current_version_id' => $current->id,
        'previous_version_id' => $previous->id,
    ]);

    expect($connection->fresh()->ensureList()->currentVersion->is($current))->toBeTrue()
        ->and($connection->fresh()->ensureList()->previousVersion->is($previous))->toBeTrue()
        ->and($connection->versions)->toHaveCount(2);
});

test('a pointer cannot reference a version that does not exist', function () {
    $connection = Connection::factory()->create();

    expect(fn () => $connection->ensureList()->update(['current_version_id' => 999]))
        ->toThrow(QueryException::class);
});

test('pruning a version clears the pointer to it and keeps the other', function () {
    $connection = Connection::factory()->create();
    $previous = ListVersion::factory()->for($connection)->create(['version_number' => 2]);
    $current = ListVersion::factory()->for($connection)->create(['version_number' => 3]);
    $connection->ensureList()->update(['current_version_id' => $current->id, 'previous_version_id' => $previous->id]);

    $previous->delete();

    expect($connection->fresh()->ensureList()->previous_version_id)->toBeNull()
        ->and($connection->fresh()->ensureList()->current_version_id)->toBe($current->id);
});

test('versions are removed with their connection even though it points at them', function () {
    $connection = Connection::factory()->create();
    $version = ListVersion::factory()->for($connection)->create();
    $connection->ensureList()->update(['current_version_id' => $version->id]);

    $connection->delete();

    expect(ListVersion::query()->count())->toBe(0);
});
