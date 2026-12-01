<?php

use App\Backup\DueBackupDispatcher;
use App\Backup\SchedulerHeartbeat;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| Scheduler heartbeat
|--------------------------------------------------------------------------
|
| Every minute, record that the scheduler is running, so the dashboard can say
| when it is not. It is registered first so that it still beats when a later
| task is slow or fails.
|
*/

Schedule::call(fn (SchedulerHeartbeat $heartbeat) => $heartbeat->beat())
    ->name('scheduler-heartbeat')
    ->everyMinute();

/*
|--------------------------------------------------------------------------
| Scheduled backups
|--------------------------------------------------------------------------
|
| Every minute, queue a backup for each connected account whose next backup is
| due. Dispatching claims each occurrence atomically, so overlapping ticks and
| several scheduler processes still queue it once. The queue worker does the
| backups, so a slow one never delays the scheduler.
|
*/

Schedule::call(fn (DueBackupDispatcher $dispatcher) => $dispatcher->dispatchDue())
    ->name('dispatch-due-backups')
    ->everyMinute();

/*
|--------------------------------------------------------------------------
| Interrupted backups
|--------------------------------------------------------------------------
|
| A backup whose worker was killed leaves its run marked as running and may
| leave files behind. Recovery fails such a run as interrupted and cleans up
| after it, and skips any account whose backup lock is held, so a backup that
| is still running is never touched. Hourly, so that no run stays unfinished
| long, even for an account that is never backed up again.
|
*/

Schedule::call(fn () => Artisan::call('backup:recover'))
    ->name('recover-interrupted-backups')
    ->hourly();
