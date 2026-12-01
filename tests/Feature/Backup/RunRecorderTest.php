<?php

use App\Backup\RunRecorder;
use App\Enums\BackupRunStatus;
use App\Enums\BackupTrigger;
use App\Models\Connection;
use App\Models\ListEntry;
use App\Models\ListVersion;
use App\Models\Snapshot;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CanonicalEntries;
use Tests\Support\StoredVersions;

test('records the start of a manual or scheduled attempt as a running run', function (BackupTrigger $trigger) {
    $this->travelTo('2026-11-27 03:00:00');
    $connection = Connection::factory()->create();

    $run = app(RunRecorder::class)->start($connection, $trigger);

    expect($run->status)->toBe(BackupRunStatus::Running)
        ->and($run->trigger)->toBe($trigger)
        ->and($run->started_at->toDateTimeString())->toBe('2026-11-27 03:00:00')
        ->and($run->finished_at)->toBeNull()
        ->and($run->connection_id)->toBe($connection->id);
})->with([
    'manual' => BackupTrigger::Manual,
    'scheduled' => BackupTrigger::Scheduled,
]);

test('completes an unchanged run without touching versions, last change or the archive', function () {
    Storage::fake('backups');
    $this->travelTo('2026-11-27 03:00:00');
    $lastChange = now()->subDays(3);
    $connection = Connection::factory()->create(['last_synced_at' => now()->subDay(), 'last_changed_at' => $lastChange]);
    $previous = StoredVersions::store($connection, CanonicalEntries::populatedList(), 1);
    $current = StoredVersions::store($connection, CanonicalEntries::populatedList(), 2);
    $connection->ensureList()->update(['previous_version_id' => $previous->id, 'current_version_id' => $current->id]);
    $run = app(RunRecorder::class)->start($connection, BackupTrigger::Scheduled);
    $this->travel(3)->seconds();

    app(RunRecorder::class)->completeUnchanged($connection, $run);

    $run->refresh();
    $connection->refresh();

    expect($run->status)->toBe(BackupRunStatus::Completed)
        ->and($run->finished_at->toDateTimeString())->toBe('2026-11-27 03:00:03')
        ->and($run->snapshot_id)->toBeNull()
        ->and([$run->added_count, $run->removed_count, $run->updated_count])->toBe([0, 0, 0])
        ->and($run->error)->toBeNull()
        ->and($connection->last_synced_at->toDateTimeString())->toBe('2026-11-27 03:00:03')
        ->and($connection->last_changed_at->equalTo($lastChange))->toBeTrue()
        ->and($connection->ensureList()->previous_version_id)->toBe($previous->id)
        ->and($connection->ensureList()->current_version_id)->toBe($current->id)
        ->and(ListVersion::count())->toBe(2)
        ->and(ListEntry::count())->toBe(4)
        ->and(Snapshot::count())->toBe(0)
        ->and(Storage::disk('backups')->allFiles())->toBe([]);
});
