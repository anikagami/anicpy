<?php

use App\Backup\BackupLock;
use App\Backup\SchedulerHeartbeat;
use App\Enums\BackupRunStatus;
use App\Enums\SchedulerStatus;
use App\Jobs\RunBackup;
use App\Models\BackupRun;
use App\Models\Connection;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Queue;

test('registers a heartbeat that runs every minute', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($event) => $event->description === 'scheduler-heartbeat');

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('* * * * *');
});

test('records that the scheduler is running whenever it runs', function () {
    $this->travelTo('2026-11-27 03:30:30');
    Queue::fake([RunBackup::class]);

    $this->artisan('schedule:run')->assertSuccessful();

    $heartbeat = app(SchedulerHeartbeat::class);
    expect($heartbeat->lastBeatAt()->toDateTimeString())->toBe('2026-11-27 03:30:30')
        ->and($heartbeat->status())->toBe(SchedulerStatus::Healthy);
});

test('registers a check that runs every minute', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($event) => $event->description === 'dispatch-due-backups');

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('* * * * *');
});

test('queues the backup of a due account when the scheduler runs', function () {
    $this->travelTo('2026-11-27 03:00:30');
    Queue::fake([RunBackup::class]);
    $connection = Connection::factory()->create(['next_backup_at' => '2026-11-27 03:00:00']);

    $this->artisan('schedule:run')->assertSuccessful();

    Queue::assertPushed(RunBackup::class, fn (RunBackup $job) => $job->account->is($connection));
});

test('registers an hourly recovery of interrupted backups', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($event) => $event->description === 'recover-interrupted-backups');

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('0 * * * *');
});

test('fails a run whose worker died when the scheduler runs recovery, and leaves a running backup alone', function () {
    $this->travelTo('2026-11-27 04:00:00');
    $dead = Connection::factory()->create();
    $running = Connection::factory()->create();
    $deadRun = BackupRun::factory()->for($dead)->create();
    $runningRun = BackupRun::factory()->for($running)->create();
    $lock = app(BackupLock::class)->for($running);
    $lock->get();

    $this->artisan('schedule:run')->assertSuccessful();

    expect($deadRun->refresh()->status)->toBe(BackupRunStatus::Failed)
        ->and($deadRun->error)->toBe('The backup was interrupted before it finished, so nothing from it was stored.')
        ->and($runningRun->refresh()->status)->toBe(BackupRunStatus::Running);
});
