<?php

use App\Enums\BackupRunStatus;
use App\Enums\BackupTrigger;
use App\Models\BackupRun;
use App\Models\Connection;
use App\Models\Snapshot;
use Illuminate\Database\QueryException;

test('a run starts as running with zero change counts', function () {
    $run = BackupRun::query()->create([
        'connection_id' => Connection::factory()->create()->id,
        'trigger' => BackupTrigger::Scheduled,
        'started_at' => now(),
    ]);

    expect($run->status)->toBe(BackupRunStatus::Running)
        ->and($run->trigger)->toBe(BackupTrigger::Scheduled)
        ->and([$run->added_count, $run->removed_count, $run->updated_count])->toBe([0, 0, 0])
        ->and($run->finished_at)->toBeNull()
        ->and($run->snapshot_id)->toBeNull()
        ->and($run->error)->toBeNull();
});

test('a finished run records its counts, end time and optional snapshot', function () {
    $snapshot = Snapshot::factory()->create();

    $run = BackupRun::factory()->for($snapshot->connection)->completed()->create([
        'snapshot_id' => $snapshot->id,
        'added_count' => 4,
        'removed_count' => 1,
        'updated_count' => 2,
    ])->fresh();

    expect($run->status)->toBe(BackupRunStatus::Completed)
        ->and($run->snapshot->is($snapshot))->toBeTrue()
        ->and([$run->added_count, $run->removed_count, $run->updated_count])->toBe([4, 1, 2])
        ->and($run->finished_at->greaterThan($run->started_at))->toBeTrue();
});

test('reports how long a run took in whole seconds, and nothing while it is running', function () {
    $finished = BackupRun::factory()->completed()->create([
        'started_at' => '2026-11-27 03:00:00',
        'finished_at' => '2026-11-27 03:02:05',
    ])->fresh();
    $running = BackupRun::factory()->create(['started_at' => '2026-11-27 03:00:00'])->fresh();

    expect($finished->durationInSeconds())->toBe(125)
        ->and($running->durationInSeconds())->toBeNull();
});

test('a failed run keeps its sanitized error', function () {
    $run = BackupRun::factory()->failed('Anica rejected the access token.')->create()->fresh();

    expect($run->status)->toBe(BackupRunStatus::Failed)
        ->and($run->error)->toBe('Anica rejected the access token.')
        ->and($run->snapshot_id)->toBeNull();
});

test('run history is preserved when its snapshot is deleted', function () {
    $snapshot = Snapshot::factory()->create();
    $run = BackupRun::factory()->for($snapshot->connection)->completed()->create(['snapshot_id' => $snapshot->id]);

    $snapshot->delete();

    expect(BackupRun::query()->count())->toBe(1)
        ->and($run->fresh()->snapshot_id)->toBeNull()
        ->and($run->fresh()->snapshot)->toBeNull();
});

test('a connection with run history cannot be deleted', function () {
    $run = BackupRun::factory()->completed()->create();

    expect(fn () => $run->connection->delete())->toThrow(QueryException::class)
        ->and($run->connection->backupRuns)->toHaveCount(1);
});

test('writes how long a run took as short text', function (string $finishedAt, string $expected) {
    $run = BackupRun::factory()->completed()->create([
        'started_at' => '2026-11-27 03:00:00',
        'finished_at' => $finishedAt,
    ])->fresh();

    expect($run->durationForHumans())->toBe($expected);
})->with([
    'under a second' => ['2026-11-27 03:00:00', '0s'],
    'seconds' => ['2026-11-27 03:00:03', '3s'],
    'minutes and seconds' => ['2026-11-27 03:02:05', '2m 5s'],
    'hours and minutes' => ['2026-11-27 04:10:30', '1h 10m'],
]);

test('writes no duration while a run is still running', function () {
    expect(BackupRun::factory()->create()->durationForHumans())->toBeNull();
});
