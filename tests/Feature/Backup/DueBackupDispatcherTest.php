<?php

use App\Backup\DueBackupDispatcher;
use App\Enums\BackupSchedule;
use App\Enums\BackupTrigger;
use App\Enums\ConnectionStatus;
use App\Jobs\RunBackup;
use App\Models\Connection;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

test('queues a scheduled backup for a due account and moves it to its next occurrence', function () {
    $this->travelTo('2026-11-27 03:00:30');
    Queue::fake([RunBackup::class]);
    $connection = Connection::factory()->create(['next_backup_at' => '2026-11-27 03:00:00']);

    $queued = app(DueBackupDispatcher::class)->dispatchDue();

    expect($queued)->toBe(1)
        ->and($connection->refresh()->next_backup_at->toDateTimeString())->toBe('2026-12-04 03:00:00');
    Queue::assertPushed(RunBackup::class, fn (RunBackup $job) => $job->account->is($connection) && $job->trigger === BackupTrigger::Scheduled && ! $job->limited);
    Queue::assertPushed(RunBackup::class, 1);
});

test('queues the same due occurrence once however many times it looks', function () {
    $this->travelTo('2026-11-27 03:00:30');
    Queue::fake([RunBackup::class]);
    Connection::factory()->create(['next_backup_at' => '2026-11-27 03:00:00']);

    $queued = [
        app(DueBackupDispatcher::class)->dispatchDue(),
        app(DueBackupDispatcher::class)->dispatchDue(),
        app(DueBackupDispatcher::class)->dispatchDue(),
    ];

    expect($queued)->toBe([1, 0, 0]);
    Queue::assertPushed(RunBackup::class, 1);
});

test('queues an occurrence once when two ticks read it before either claimed it', function () {
    $this->travelTo('2026-11-27 03:00:30');
    Queue::fake([RunBackup::class]);
    $created = Connection::factory()->create(['next_backup_at' => '2026-11-27 03:00:00']);
    $firstTick = Connection::findOrFail($created->id);
    $secondTick = Connection::findOrFail($created->id);
    $dispatcher = app(DueBackupDispatcher::class);

    $first = $dispatcher->queueIfStillDue($firstTick, CarbonImmutable::now());
    $second = $dispatcher->queueIfStillDue($secondTick, CarbonImmutable::now());

    expect([$first, $second])->toBe([true, false])
        ->and($created->refresh()->next_backup_at->toDateTimeString())->toBe('2026-12-04 03:00:00');
    Queue::assertPushed(RunBackup::class, 1);
});

test('queues the next occurrence a full interval later, and not before', function () {
    Queue::fake([RunBackup::class]);
    $connection = Connection::factory()->create(['next_backup_at' => '2026-11-27 03:00:00']);

    $this->travelTo('2026-11-27 03:00:30');
    app(DueBackupDispatcher::class)->dispatchDue();
    $this->travelTo('2026-12-03 03:00:30');
    $early = app(DueBackupDispatcher::class)->dispatchDue();
    $this->travelTo('2026-12-04 03:00:30');
    app(DueBackupDispatcher::class)->dispatchDue();

    expect($early)->toBe(0)
        ->and($connection->refresh()->next_backup_at->toDateTimeString())->toBe('2026-12-11 03:00:00');
    Queue::assertPushed(RunBackup::class, 2);
});

test('queues one backup for an account that was due while the scheduler was not running', function () {
    $this->travelTo('2026-11-30 10:00:00');
    Queue::fake([RunBackup::class]);
    $connection = Connection::factory()->create(['next_backup_at' => '2026-11-27 03:00:00']);

    $queued = app(DueBackupDispatcher::class)->dispatchDue();

    expect($queued)->toBe(1)
        ->and($connection->refresh()->next_backup_at->toDateTimeString())->toBe('2026-12-04 03:00:00');
});

test('queues a backup for each due account and leaves the others alone', function () {
    $this->travelTo('2026-11-27 03:00:30');
    Queue::fake([RunBackup::class]);
    $first = Connection::factory()->create(['next_backup_at' => '2026-11-27 03:00:00']);
    $second = Connection::factory()->create(['next_backup_at' => '2026-11-27 02:00:00', 'schedule' => BackupSchedule::Monthly]);
    $later = Connection::factory()->create(['next_backup_at' => '2026-11-27 03:01:00']);

    $queued = app(DueBackupDispatcher::class)->dispatchDue();

    expect($queued)->toBe(2)
        ->and($later->refresh()->next_backup_at->toDateTimeString())->toBe('2026-11-27 03:01:00');
    Queue::assertPushed(RunBackup::class, fn (RunBackup $job) => $job->account->is($first));
    Queue::assertPushed(RunBackup::class, fn (RunBackup $job) => $job->account->is($second));
    Queue::assertNotPushed(RunBackup::class, fn (RunBackup $job) => $job->account->is($later));
});

test('does not queue a backup for an account that is not both connected and scheduled', function (array $attributes) {
    $this->travelTo('2026-11-27 03:00:30');
    Queue::fake([RunBackup::class]);
    $connection = Connection::factory()->create(array_merge(['next_backup_at' => '2026-11-27 03:00:00'], $attributes));
    $dueTime = $connection->next_backup_at->toDateTimeString();

    $queued = app(DueBackupDispatcher::class)->dispatchDue();

    expect($queued)->toBe(0)
        ->and($connection->refresh()->next_backup_at?->toDateTimeString())->toBe($dueTime);
    Queue::assertNothingPushed();
})->with([
    'disconnected' => [['status' => ConnectionStatus::Disconnected]],
    'reauthorization required' => [['status' => ConnectionStatus::ReauthorizationRequired]],
    'manual only' => [['schedule' => BackupSchedule::Manual]],
]);

test('does not queue a backup for an account with no due time', function () {
    $this->travelTo('2026-11-27 03:00:30');
    Queue::fake([RunBackup::class]);
    Connection::factory()->create(['next_backup_at' => null]);

    $queued = app(DueBackupDispatcher::class)->dispatchDue();

    expect($queued)->toBe(0);
    Queue::assertNothingPushed();
});

test('leaves the occurrence due when the backup cannot be queued', function () {
    $this->travelTo('2026-11-27 03:00:30');
    $connection = Connection::factory()->create(['next_backup_at' => '2026-11-27 03:00:00']);
    config(['queue.default' => 'database']);
    Schema::drop('jobs');

    expect(fn () => app(DueBackupDispatcher::class)->dispatchDue())->toThrow(QueryException::class);

    expect($connection->refresh()->next_backup_at->toDateTimeString())->toBe('2026-11-27 03:00:00');
});
