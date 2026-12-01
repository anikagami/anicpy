<?php

use App\Backup\BackupService;
use App\Enums\BackupRunStatus;
use App\Enums\BackupTrigger;
use App\Integrations\Exceptions\ProviderException;
use App\Models\BackupRun;
use App\Models\Snapshot;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CanonicalEntries;
use Tests\Support\ScriptedProvider;

beforeEach(function () {
    Storage::fake('backups');
    $this->provider = ScriptedProvider::register();
});

/**
 * Back up a list that has the given number of entries, so that each size is its own version.
 */
function backUpEntries(ScriptedProvider $provider, $connection, int $entries): BackupRun
{
    $provider->list = CanonicalEntries::animeListOf(array_map(
        fn (int $id): array => ['providerMediaId' => (string) $id, 'title' => "Show {$id}"],
        range(1, $entries),
    ));

    return app(BackupService::class)->run($connection, BackupTrigger::Manual);
}

/**
 * @return list<int>
 */
function keptSnapshotVersions(): array
{
    return Snapshot::query()->orderBy('version_number')->pluck('version_number')->all();
}

test('keeps every snapshot when no retention is set', function () {
    $connection = $this->provider->connection();

    foreach ([1, 2, 3, 4] as $entries) {
        backUpEntries($this->provider, $connection, $entries);
    }

    expect(keptSnapshotVersions())->toBe([1, 2, 3, 4])
        ->and(Storage::disk('backups')->allFiles())->toHaveCount(4);
});

test('prunes the snapshots beyond the latest N after a backup creates a version', function () {
    $connection = $this->provider->connection(attributes: ['retention_keep_last' => 2]);

    foreach ([1, 2, 3] as $entries) {
        $run = backUpEntries($this->provider, $connection, $entries);
        expect($run->status)->toBe(BackupRunStatus::Completed);
    }

    expect(keptSnapshotVersions())->toBe([2, 3])
        ->and(Storage::disk('backups')->allFiles())->toHaveCount(2)
        ->and(BackupRun::query()->where('status', BackupRunStatus::Completed)->count())->toBe(3)
        ->and(BackupRun::query()->orderBy('id')->first()->snapshot_id)->toBeNull();
});

test('prunes by age after a backup that found nothing new, since a snapshot ages while the list stays the same', function () {
    $this->travelTo('2026-11-01 03:00:00');
    $connection = $this->provider->connection(attributes: ['retention_max_age_days' => 2]);

    foreach ([1, 2, 3] as $entries) {
        backUpEntries($this->provider, $connection, $entries);
    }

    expect(keptSnapshotVersions())->toBe([1, 2, 3]);

    $this->travelTo('2026-11-10 03:00:00');
    $run = app(BackupService::class)->run($connection, BackupTrigger::Scheduled);

    expect($run->status)->toBe(BackupRunStatus::Completed)
        ->and($run->snapshot_id)->toBeNull()
        ->and(keptSnapshotVersions())->toBe([2, 3]);
});

test('prunes nothing after a backup that failed', function () {
    $connection = $this->provider->connection(attributes: ['retention_keep_last' => 1]);
    backUpEntries($this->provider, $connection, 1);
    backUpEntries($this->provider, $connection, 2);
    Snapshot::factory()->for($connection)->count(2)
        ->sequence(fn ($sequence) => ['version_number' => 10 + $sequence->index])
        ->create();
    $this->provider->failure = new ProviderException('Anica could not be reached.');

    $run = app(BackupService::class)->run($connection, BackupTrigger::Manual);

    expect($run->status)->toBe(BackupRunStatus::Failed)
        ->and(keptSnapshotVersions())->toBe([1, 2, 10, 11]);
});

test('a pruning failure is reported and never turns a successful backup into a failed one', function () {
    Exceptions::fake();
    $connection = $this->provider->connection(attributes: ['retention_keep_last' => 1]);
    backUpEntries($this->provider, $connection, 1);
    backUpEntries($this->provider, $connection, 2);
    DB::unprepared('CREATE TRIGGER block_snapshot_deletes BEFORE DELETE ON snapshots BEGIN SELECT RAISE(ABORT, "blocked"); END;');

    $run = backUpEntries($this->provider, $connection, 3);

    Exceptions::assertReported(QueryException::class);
    expect($run->status)->toBe(BackupRunStatus::Completed)
        ->and($run->error)->toBeNull()
        ->and($run->snapshot_id)->not->toBeNull()
        ->and(keptSnapshotVersions())->toBe([1, 2, 3])
        ->and($connection->refresh()->ensureList()->currentVersion->version_number)->toBe(3);
});
