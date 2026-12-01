<?php

use App\Enums\BackupTrigger;
use App\Events\ConnectionPaired;
use App\Jobs\RunBackup;
use App\Models\Connection;
use Illuminate\Support\Facades\Queue;

test('queues a backup of the account once it is paired or reconnected', function (bool $reconnected) {
    $connection = Connection::factory()->create();
    Queue::fake([RunBackup::class]);

    ConnectionPaired::dispatch($connection, $reconnected);

    Queue::assertPushed(RunBackup::class, fn (RunBackup $job) => $job->account->is($connection) && $job->trigger === BackupTrigger::Manual);
    Queue::assertPushed(RunBackup::class, 1);
})->with([
    'new account' => false,
    'reconnected account' => true,
]);
