<?php

use App\Backup\BackupSettings;
use App\Enums\BackupSchedule;
use App\Events\BackupFinished;
use App\Jobs\ReportBackupStatus;
use App\Models\BackupRun;
use App\Models\Connection;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake([ReportBackupStatus::class]);
});

test('queues a report of how the backup went once reporting is on', function (string $state, bool $succeeded) {
    app(BackupSettings::class)->saveReportsStatusToAnica(true);
    $connection = Connection::factory()->create(['provider' => 'anica', 'schedule' => BackupSchedule::EveryTwoWeeks]);
    $run = BackupRun::factory()->for($connection)->{$state}()->create();

    BackupFinished::dispatch($connection, $run);

    Queue::assertPushed(ReportBackupStatus::class, 1);
    Queue::assertPushed(ReportBackupStatus::class, fn (ReportBackupStatus $job) => $job->account->is($connection) && $job->succeeded === $succeeded && $job->schedule === BackupSchedule::EveryTwoWeeks);
})->with([
    'a completed backup' => ['completed', true],
    'a failed backup' => ['failed', false],
]);

test('queues nothing while reporting is off, which is how it starts', function () {
    $connection = Connection::factory()->create(['provider' => 'anica']);
    $run = BackupRun::factory()->for($connection)->completed()->create();

    BackupFinished::dispatch($connection, $run);

    Queue::assertNothingPushed();
});

test('queues nothing for an account of another provider', function () {
    app(BackupSettings::class)->saveReportsStatusToAnica(true);
    $connection = Connection::factory()->create(['provider' => 'anilist']);
    $run = BackupRun::factory()->for($connection)->completed()->create();

    BackupFinished::dispatch($connection, $run);

    Queue::assertNothingPushed();
});
