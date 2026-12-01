<?php

use App\Backup\BackupQueue;
use App\Backup\DueBackupDispatcher;
use App\Backup\ManualBackupLimit;
use App\Enums\BackupRunStatus;
use App\Enums\BackupTrigger;
use App\Enums\MediaType;
use App\Jobs\RunBackup;
use App\Models\BackupRun;
use App\Models\Connection;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CanonicalEntries;
use Tests\Support\ScriptedProvider;

/**
 * Create an account that backs up anime and manga.
 */
function accountThatBacksUpBoth(array $attributes = []): Connection
{
    $connection = Connection::factory()->create($attributes);
    $connection->ensureList(MediaType::Manga);

    return $connection;
}

test('queues one backup for each list the account backs up', function () {
    Queue::fake([RunBackup::class]);
    $connection = accountThatBacksUpBoth();

    $queued = app(BackupQueue::class)->dispatch($connection, BackupTrigger::Manual);

    expect($queued)->toBe(2);
    Queue::assertPushed(RunBackup::class, 2);
    Queue::assertPushed(RunBackup::class, fn (RunBackup $job) => $job->account->is($connection) && $job->mediaType === MediaType::Anime);
    Queue::assertPushed(RunBackup::class, fn (RunBackup $job) => $job->account->is($connection) && $job->mediaType === MediaType::Manga);
});

test('queues nothing for a list that is switched off', function () {
    Queue::fake([RunBackup::class]);
    $connection = accountThatBacksUpBoth();
    $connection->ensureList(MediaType::Manga)->update(['enabled' => false]);

    app(BackupQueue::class)->dispatch($connection->refresh(), BackupTrigger::Manual);

    Queue::assertPushed(RunBackup::class, 1);
    Queue::assertPushed(RunBackup::class, fn (RunBackup $job) => $job->mediaType === MediaType::Anime);
});

test('the scheduler queues every list of a due account at once', function () {
    $this->travelTo('2026-11-27 03:00:30');
    Queue::fake([RunBackup::class]);
    accountThatBacksUpBoth(['next_backup_at' => '2026-11-27 03:00:00']);

    $queued = app(DueBackupDispatcher::class)->dispatchDue();

    expect($queued)->toBe(1);
    Queue::assertPushed(RunBackup::class, 2);
    Queue::assertPushed(RunBackup::class, fn (RunBackup $job) => $job->trigger === BackupTrigger::Scheduled && ! $job->limited);
});

test('a backup by hand skips the list that was backed up too recently and queues the other', function () {
    $this->travelTo('2026-11-27 12:00:00');
    Queue::fake([RunBackup::class]);
    $connection = accountThatBacksUpBoth();
    $connection->ensureList(MediaType::Anime)->update(['last_synced_at' => '2026-11-27 06:00:00']);

    $queued = app(BackupQueue::class)->dispatch($connection, BackupTrigger::Manual, limited: true);

    expect($queued)->toBe(1);
    Queue::assertPushed(RunBackup::class, 1);
    Queue::assertPushed(RunBackup::class, fn (RunBackup $job) => $job->mediaType === MediaType::Manga && $job->limited);
});

test('counts the manual limit for each list, and refuses the account only when every list is limited', function () {
    $this->travelTo('2026-11-27 12:00:00');
    $connection = accountThatBacksUpBoth();
    $connection->ensureList(MediaType::Anime)->update(['last_synced_at' => '2026-11-27 06:00:00']);
    $limit = app(ManualBackupLimit::class);

    expect($limit->availableAt($connection, MediaType::Anime)->toDateTimeString())->toBe('2026-11-28 06:00:00')
        ->and($limit->availableAt($connection, MediaType::Manga))->toBeNull()
        ->and($limit->availableAt($connection))->toBeNull()
        ->and($limit->refusal($connection, 'akira'))->toBeNull();

    $connection->ensureList(MediaType::Manga)->update(['last_synced_at' => '2026-11-27 09:00:00']);

    expect($limit->availableAt($connection->refresh())->toDateTimeString())->toBe('2026-11-28 06:00:00')
        ->and($limit->refusal($connection, 'akira', MediaType::Manga))->toContain('limited to one every 24 hours')
        ->and($limit->refusal($connection, 'akira'))->not->toBeNull();
});

test('a failed manga backup does not hold back a manual backup of the anime list', function () {
    $this->travelTo('2026-11-27 12:00:00');
    $connection = accountThatBacksUpBoth();
    BackupRun::factory()->for($connection)->failed()->create(['media_type' => MediaType::Manga, 'started_at' => now()->subMinute()]);
    $limit = app(ManualBackupLimit::class);

    expect($limit->availableAt($connection, MediaType::Manga))->not->toBeNull()
        ->and($limit->availableAt($connection, MediaType::Anime))->toBeNull();
});

test('queues the first backup of a list that was just switched on, unless it was backed up too recently', function () {
    $this->travelTo('2026-11-27 12:00:00');
    Queue::fake([RunBackup::class]);
    $connection = accountThatBacksUpBoth();
    $queue = app(BackupQueue::class);

    $queue->dispatchList($connection, BackupTrigger::Manual, MediaType::Manga, limited: true);
    $connection->ensureList(MediaType::Manga)->update(['last_synced_at' => '2026-11-27 06:00:00']);
    $skipped = $queue->dispatchList($connection, BackupTrigger::Manual, MediaType::Manga, limited: true);

    expect($skipped)->toBeFalse();
    Queue::assertPushed(RunBackup::class, 1);
});

test('a queued backup of a list that was switched off in the meantime does nothing', function () {
    Storage::fake('backups');
    $provider = ScriptedProvider::register();
    $provider->mediaTypes = [MediaType::Anime, MediaType::Manga];
    $provider->otherLists['manga'] = CanonicalEntries::populatedList();
    $connection = $provider->connection();
    $connection->ensureList(MediaType::Manga)->update(['enabled' => false]);

    RunBackup::dispatch($connection, BackupTrigger::Scheduled, false, MediaType::Manga);

    expect(BackupRun::count())->toBe(0)
        ->and($provider->tokensUsed)->toBe([]);
});

test('runs the backup of the list the job was queued for', function () {
    Storage::fake('backups');
    $provider = ScriptedProvider::register();
    $provider->mediaTypes = [MediaType::Anime, MediaType::Manga];
    $provider->otherLists['manga'] = CanonicalEntries::populatedList();
    $connection = $provider->connection();
    $connection->ensureList(MediaType::Manga);

    RunBackup::dispatch($connection, BackupTrigger::Manual, false, MediaType::Manga);

    $run = BackupRun::sole();

    expect($run->media_type)->toBe(MediaType::Manga)
        ->and($run->status)->toBe(BackupRunStatus::Completed)
        ->and($provider->typesFetched)->toBe([MediaType::Manga]);
});

test('serves the two lists of an account one after the other when a manual request is made for both', function () {
    Storage::fake('backups');
    $provider = ScriptedProvider::register();
    $provider->mediaTypes = [MediaType::Anime, MediaType::Manga];
    $provider->list = CanonicalEntries::populatedList();
    $provider->otherLists['manga'] = CanonicalEntries::populatedList();
    $connection = $provider->connection();
    $connection->ensureList(MediaType::Manga);

    app(BackupQueue::class)->dispatch($connection->refresh(), BackupTrigger::Manual, limited: true);

    expect(BackupRun::query()->orderBy('id')->pluck('media_type')->all())->toBe([MediaType::Anime, MediaType::Manga])
        ->and(BackupRun::query()->where('status', BackupRunStatus::Completed)->count())->toBe(2);
});
