<?php

use App\Backup\BackupInProgressException;
use App\Backup\BackupLock;
use App\Backup\BackupService;
use App\Backup\BackupSettings;
use App\Backup\ListVersionReader;
use App\Backup\SnapshotReader;
use App\Enums\BackupRunStatus;
use App\Enums\BackupSchedule;
use App\Enums\BackupTrigger;
use App\Enums\ConnectionStatus;
use App\Events\BackupFinished;
use App\Integrations\Data\MediaList;
use App\Integrations\Exceptions\ProviderException;
use App\Integrations\Exceptions\ReauthorizationRequiredException;
use App\Models\BackupRun;
use App\Models\Connection;
use App\Models\ListEntry;
use App\Models\ListVersion;
use App\Models\Snapshot;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CanonicalEntries;
use Tests\Support\ScriptedProvider;

test('stores the first backup as version 1 with a snapshot file', function () {
    Storage::fake('backups');
    $this->travelTo('2026-11-27 03:00:00');
    $provider = ScriptedProvider::register();
    $provider->list = CanonicalEntries::populatedList();
    $connection = $provider->connection();

    $run = app(BackupService::class)->run($connection, BackupTrigger::Manual);

    $snapshot = Snapshot::firstOrFail();
    $connection->refresh();

    expect($run->status)->toBe(BackupRunStatus::Completed)
        ->and($run->trigger)->toBe(BackupTrigger::Manual)
        ->and($run->snapshot_id)->toBe($snapshot->id)
        ->and([$run->added_count, $run->removed_count, $run->updated_count])->toBe([2, 0, 0])
        ->and($run->error)->toBeNull()
        ->and($snapshot->version_number)->toBe(1)
        ->and(Storage::disk('backups')->allFiles())->toBe([$snapshot->path])
        ->and($snapshot->path)->toBe("scripted/{$connection->uuid}/2026/11/20261127T030000Z-v0001.json.gz")
        ->and($connection->ensureList()->currentVersion->entry_count)->toBe(2)
        ->and($connection->last_synced_at->toDateTimeString())->toBe('2026-11-27 03:00:00')
        ->and($connection->last_changed_at->toDateTimeString())->toBe('2026-11-27 03:00:00')
        ->and($provider->tokensUsed)->toBe(['token']);
});

test('stores a verified empty list as the first version', function () {
    Storage::fake('backups');
    $provider = ScriptedProvider::register();
    $connection = $provider->connection();

    $run = app(BackupService::class)->run($connection, BackupTrigger::Scheduled);

    expect($run->status)->toBe(BackupRunStatus::Completed)
        ->and(Snapshot::firstOrFail()->entry_count)->toBe(0)
        ->and($connection->refresh()->ensureList()->currentVersion->version_number)->toBe(1);
});

test('completes an unchanged backup without a new version, file or snapshot', function () {
    Storage::fake('backups');
    $this->travelTo('2026-11-27 03:00:00');
    $provider = ScriptedProvider::register();
    $provider->list = CanonicalEntries::populatedList();
    $connection = $provider->connection();
    app(BackupService::class)->run($connection, BackupTrigger::Scheduled);
    $this->travelTo('2026-11-28 03:00:00');

    $run = app(BackupService::class)->run($connection, BackupTrigger::Scheduled);

    $connection->refresh();

    expect($run->status)->toBe(BackupRunStatus::Completed)
        ->and($run->snapshot_id)->toBeNull()
        ->and(Snapshot::count())->toBe(1)
        ->and(ListVersion::count())->toBe(1)
        ->and(Storage::disk('backups')->allFiles())->toHaveCount(1)
        ->and($connection->last_synced_at->toDateTimeString())->toBe('2026-11-28 03:00:00')
        ->and($connection->last_changed_at->toDateTimeString())->toBe('2026-11-27 03:00:00');
});

test('keeps only the two latest versions across an initial, unchanged, changed, unchanged and changed backup', function () {
    Storage::fake('backups');
    $provider = ScriptedProvider::register();
    $connection = $provider->connection();
    $service = app(BackupService::class);
    $lists = [
        CanonicalEntries::populatedList(),
        CanonicalEntries::populatedList(),
        new MediaList([CanonicalEntries::animeEntry(['providerMediaId' => '1', 'episodesWatched' => 4])]),
        new MediaList([CanonicalEntries::animeEntry(['providerMediaId' => '1', 'episodesWatched' => 4])]),
        new MediaList([CanonicalEntries::animeEntry(['providerMediaId' => '1', 'episodesWatched' => 5])]),
    ];

    foreach ($lists as $index => $list) {
        $this->travelTo(now()->startOfDay()->addDays($index + 1)->addHours(3));
        $provider->list = $list;
        $service->run($connection, BackupTrigger::Scheduled);
    }

    expect(BackupRun::where('status', BackupRunStatus::Completed)->count())->toBe(5)
        ->and(Snapshot::orderBy('version_number')->pluck('version_number')->all())->toBe([1, 2, 3])
        ->and(ListVersion::orderBy('version_number')->pluck('version_number')->all())->toBe([2, 3])
        ->and(Storage::disk('backups')->allFiles())->toHaveCount(3)
        ->and($connection->refresh()->ensureList()->previousVersion->version_number)->toBe(2)
        ->and($connection->ensureList()->currentVersion->version_number)->toBe(3);
});

test('an unchanged backup preserves the previous distinct version instead of replacing it with a copy of the current one', function () {
    Storage::fake('backups');
    $provider = ScriptedProvider::register();
    $connection = $provider->connection();
    $service = app(BackupService::class);
    $provider->list = new MediaList([CanonicalEntries::animeEntry(['providerMediaId' => '1', 'episodesWatched' => 3])]);
    $service->run($connection, BackupTrigger::Scheduled);
    $provider->list = new MediaList([CanonicalEntries::animeEntry(['providerMediaId' => '1', 'episodesWatched' => 4])]);
    $service->run($connection, BackupTrigger::Scheduled);

    $service->run($connection, BackupTrigger::Scheduled);

    $connection->refresh();

    expect($connection->ensureList()->previousVersion->version_number)->toBe(1)
        ->and($connection->ensureList()->previousVersion->entries()->sole()->field('episodes_watched'))->toBe(3)
        ->and($connection->ensureList()->currentVersion->version_number)->toBe(2)
        ->and($connection->ensureList()->currentVersion->entries()->sole()->field('episodes_watched'))->toBe(4)
        ->and(ListVersion::orderBy('version_number')->pluck('version_number')->all())->toBe([1, 2])
        ->and(Snapshot::count())->toBe(2);
});

test('records a failed retrieval and keeps the committed versions, snapshots and files', function () {
    Storage::fake('backups');
    $provider = ScriptedProvider::register();
    $provider->list = CanonicalEntries::populatedList();
    $connection = $provider->connection();
    app(BackupService::class)->run($connection, BackupTrigger::Scheduled);
    $syncedAt = $connection->refresh()->last_synced_at;
    $this->travel(1)->day();
    $provider->failure = new ProviderException('Anica did not return the complete list.');

    $run = app(BackupService::class)->run($connection, BackupTrigger::Scheduled);

    $connection->refresh();

    expect($run->status)->toBe(BackupRunStatus::Failed)
        ->and($run->error)->toBe('Anica did not return the complete list.')
        ->and($run->finished_at)->not->toBeNull()
        ->and($run->snapshot_id)->toBeNull()
        ->and(Snapshot::count())->toBe(1)
        ->and(ListVersion::count())->toBe(1)
        ->and(ListEntry::count())->toBe(2)
        ->and(Storage::disk('backups')->allFiles())->toHaveCount(1)
        ->and($connection->last_synced_at->equalTo($syncedAt))->toBeTrue();
});

test('flags the connection when the provider rejects its credentials', function () {
    Storage::fake('backups');
    $provider = ScriptedProvider::register();
    $provider->failure = new ReauthorizationRequiredException('Anica rejected the credentials. Authorize the account again.');
    $connection = $provider->connection();

    $run = app(BackupService::class)->run($connection, BackupTrigger::Manual);

    expect($run->status)->toBe(BackupRunStatus::Failed)
        ->and($run->error)->toBe('Anica rejected the credentials. Authorize the account again.')
        ->and($connection->status)->toBe(ConnectionStatus::ReauthorizationRequired)
        ->and(Snapshot::count())->toBe(0);
});

test('does not request a list for a disconnected account', function () {
    $provider = ScriptedProvider::register();
    $connection = $provider->connection(attributes: ['status' => ConnectionStatus::Disconnected]);

    $run = app(BackupService::class)->run($connection, BackupTrigger::Scheduled);

    expect($run->status)->toBe(BackupRunStatus::Failed)
        ->and($run->error)->toBe('This account is disconnected.')
        ->and($provider->tokensUsed)->toBe([])
        ->and($connection->refresh()->status)->toBe(ConnectionStatus::Disconnected);
});

test('records a generic failure for an unexpected error and reports the details only to the log', function () {
    Exceptions::fake();
    Storage::fake('backups');
    $provider = ScriptedProvider::register();
    $provider->failure = new RuntimeException('SQLSTATE[HY000] token=secret-access-token at /var/www/app');
    $connection = $provider->connection();

    $run = app(BackupService::class)->run($connection, BackupTrigger::Manual);

    expect($run->status)->toBe(BackupRunStatus::Failed)
        ->and($run->error)->toBe('The backup failed unexpectedly. The details are in the application log.')
        ->and($run->error)->not->toContain('secret-access-token');
    Exceptions::assertReported(fn (RuntimeException $exception) => str_contains($exception->getMessage(), 'secret-access-token'));
});

test('records a failed archive write and leaves no file and no version', function () {
    Exceptions::fake();
    Storage::fake('backups');
    $provider = ScriptedProvider::register();
    $provider->list = CanonicalEntries::populatedList();
    $connection = $provider->connection();
    Storage::disk('backups')->put("scripted/{$connection->uuid}/tmp", 'a file where the temporary directory belongs');

    $run = app(BackupService::class)->run($connection, BackupTrigger::Manual);

    expect($run->status)->toBe(BackupRunStatus::Failed)
        ->and($run->error)->toBe('The snapshot could not be written.')
        ->and(Storage::disk('backups')->allFiles())->toBe(["scripted/{$connection->uuid}/tmp"])
        ->and(Snapshot::count())->toBe(0)
        ->and(ListVersion::count())->toBe(0)
        ->and($connection->refresh()->ensureList()->current_version_id)->toBeNull()
        ->and($connection->last_synced_at)->toBeNull();
});

test('keeps the last committed versions and removes the file when the database transaction fails', function () {
    Exceptions::fake();
    Storage::fake('backups');
    $provider = ScriptedProvider::register();
    $provider->list = CanonicalEntries::populatedList();
    $connection = $provider->connection();
    app(BackupService::class)->run($connection, BackupTrigger::Scheduled);
    $firstFile = Storage::disk('backups')->allFiles();
    $this->travel(1)->day();
    $provider->list = new MediaList([CanonicalEntries::animeEntry(['providerMediaId' => '1', 'episodesWatched' => 4])]);
    DB::listen(function ($query): void {
        if (str_starts_with($query->sql, 'update "connections"')) {
            throw new RuntimeException('simulated failure');
        }
    });

    $run = app(BackupService::class)->run($connection, BackupTrigger::Scheduled);

    expect($run->status)->toBe(BackupRunStatus::Failed)
        ->and($run->error)->toBe('The backup failed unexpectedly. The details are in the application log.')
        ->and(Snapshot::pluck('version_number')->all())->toBe([1])
        ->and(ListVersion::pluck('version_number')->all())->toBe([1])
        ->and(Storage::disk('backups')->allFiles())->toBe($firstFile)
        ->and($connection->refresh()->ensureList()->currentVersion->version_number)->toBe(1);
});

test('keeps the old data readable and lets the next backup succeed after a failed write, a checksum mismatch or a rollback', function (Closure $injectFault, string $error) {
    Exceptions::fake();
    $fake = Storage::fake('backups');
    $disk = new class($fake->getDriver(), $fake->getAdapter(), $fake->getConfig()) extends FilesystemAdapter
    {
        public bool $corruptWrites = false;

        public function put($path, $contents, $options = []): string|bool
        {
            return parent::put($path, $this->corruptWrites ? $contents.'!' : $contents, $options);
        }
    };
    Storage::set('backups', $disk);
    $this->travelTo('2026-11-27 03:00:00');
    $provider = ScriptedProvider::register();
    $provider->list = CanonicalEntries::populatedList();
    $connection = $provider->connection();
    $service = app(BackupService::class);
    $service->run($connection, BackupTrigger::Scheduled);
    $firstSnapshot = Snapshot::sole();
    $firstFiles = $disk->allFiles();
    $this->travelTo('2026-12-02 03:00:00');
    $provider->list = new MediaList([CanonicalEntries::animeEntry(['providerMediaId' => '1', 'episodesWatched' => 4])]);
    $repair = $injectFault($disk, $connection);

    $failed = $service->run($connection, BackupTrigger::Scheduled);
    $repair();

    $connection->refresh();

    expect($failed->status)->toBe(BackupRunStatus::Failed)
        ->and($failed->error)->toContain($error)
        ->and($connection->ensureList()->currentVersion->version_number)->toBe(1)
        ->and(app(ListVersionReader::class)->read($connection->ensureList()->currentVersion)->contentHash)->toBe($firstSnapshot->content_hash)
        ->and(app(SnapshotReader::class)->list($firstSnapshot)->contentHash)->toBe($firstSnapshot->content_hash)
        ->and(Snapshot::count())->toBe(1)
        ->and($disk->allFiles())->toBe($firstFiles);

    $retried = $service->run($connection, BackupTrigger::Scheduled);

    $connection->refresh();

    expect($retried->status)->toBe(BackupRunStatus::Completed)
        ->and($retried->snapshot_id)->not->toBeNull()
        ->and($connection->ensureList()->currentVersion->version_number)->toBe(2)
        ->and($connection->ensureList()->previousVersion->version_number)->toBe(1)
        ->and(Snapshot::orderBy('version_number')->pluck('version_number')->all())->toBe([1, 2])
        ->and($disk->allFiles())->toHaveCount(2);
})->with([
    'a snapshot that cannot be moved into place' => [function (FilesystemAdapter $disk, Connection $connection): Closure {
        $blocker = "scripted/{$connection->uuid}/2026/12";
        $disk->put($blocker, 'a file where the month directory belongs');

        return fn () => $disk->delete($blocker);
    }, 'The snapshot could not be moved into place.'],
    'stored bytes that do not match the checksum' => [function (FilesystemAdapter $disk): Closure {
        $disk->corruptWrites = true;

        return fn () => $disk->corruptWrites = false;
    }, 'The stored snapshot does not match what was written, so it was discarded.'],
    'a database failure after the file was moved into place' => [function (): Closure {
        $armed = true;
        DB::listen(function ($query) use (&$armed): void {
            if ($armed && str_starts_with($query->sql, 'update "connections"')) {
                throw new RuntimeException('simulated failure');
            }
        });

        return function () use (&$armed): void {
            $armed = false;
        };
    }, 'The backup failed unexpectedly. The details are in the application log.'],
]);

test('says in the run when a file that was not stored could not be removed', function () {
    Exceptions::fake();
    $fake = Storage::fake('backups');
    $stubborn = new class($fake->getDriver(), $fake->getAdapter(), $fake->getConfig()) extends FilesystemAdapter
    {
        public function delete($paths): bool
        {
            return false;
        }
    };
    Storage::set('backups', $stubborn);
    $provider = ScriptedProvider::register();
    $provider->list = CanonicalEntries::populatedList();
    $connection = $provider->connection();
    DB::listen(function ($query): void {
        if (str_starts_with($query->sql, 'update "connections"')) {
            throw new RuntimeException('simulated failure');
        }
    });

    $run = app(BackupService::class)->run($connection, BackupTrigger::Scheduled);

    expect($run->status)->toBe(BackupRunStatus::Failed)
        ->and($run->error)->toContain('A snapshot file that was not stored remains in the archive and will be removed by recovery.')
        ->and(Snapshot::count())->toBe(0)
        ->and($stubborn->allFiles())->toHaveCount(1);
});

test('never overwrites or removes an archive that a snapshot indexes at the path it tried to write', function () {
    Storage::fake('backups');
    $this->travelTo('2026-11-27 03:00:00');
    $provider = ScriptedProvider::register();
    $provider->list = CanonicalEntries::populatedList();
    $connection = $provider->connection();
    $existing = "scripted/{$connection->uuid}/2026/11/20261127T030000Z-v0001.json.gz";
    Storage::disk('backups')->put($existing, 'an archive that must survive');
    Snapshot::factory()->for($connection)->create(['version_number' => 1, 'path' => $existing]);

    $run = app(BackupService::class)->run($connection, BackupTrigger::Scheduled);

    expect($run->status)->toBe(BackupRunStatus::Failed)
        ->and($run->error)->toContain('never overwritten')
        ->and(Storage::disk('backups')->get($existing))->toBe('an archive that must survive')
        ->and(Snapshot::count())->toBe(1);
});

test('removes what an earlier crashed backup left behind before it starts', function () {
    Storage::fake('backups');
    $this->travelTo('2026-11-27 03:00:00');
    $provider = ScriptedProvider::register();
    $provider->list = CanonicalEntries::populatedList();
    $connection = $provider->connection();
    $orphan = "scripted/{$connection->uuid}/2026/11/20261127T030000Z-v0001.json.gz";
    $abandoned = "scripted/{$connection->uuid}/tmp/3c0f3a56-6a34-4a0c-9a43-6a7b8a2c1d11.part";
    Storage::disk('backups')->put($orphan, 'renamed into place but never indexed');
    Storage::disk('backups')->put($abandoned, 'partial');
    $crashed = BackupRun::factory()->for($connection)->create();

    $run = app(BackupService::class)->run($connection, BackupTrigger::Scheduled);

    $snapshot = Snapshot::firstOrFail();

    expect($run->status)->toBe(BackupRunStatus::Completed)
        ->and($crashed->refresh()->status)->toBe(BackupRunStatus::Failed)
        ->and($snapshot->path)->toBe($orphan)
        ->and(json_decode((string) gzdecode(Storage::disk('backups')->get($orphan)), true)['backup_version'])->toBe(1)
        ->and(Storage::disk('backups')->allFiles())->toBe([$orphan])
        ->and(Snapshot::count())->toBe(1)
        ->and(ListVersion::count())->toBe(1);
});

test('stores a retried backup once even though the failed attempt left its file behind', function () {
    Exceptions::fake();
    $this->travelTo('2026-11-27 03:00:00');
    $fake = Storage::fake('backups');
    $stubborn = new class($fake->getDriver(), $fake->getAdapter(), $fake->getConfig()) extends FilesystemAdapter
    {
        public function delete($paths): bool
        {
            return false;
        }
    };
    Storage::set('backups', $stubborn);
    $provider = ScriptedProvider::register();
    $provider->list = CanonicalEntries::populatedList();
    $connection = $provider->connection();
    $crash = true;
    DB::listen(function ($query) use (&$crash): void {
        if ($crash && str_starts_with($query->sql, 'update "connections"')) {
            throw new RuntimeException('simulated crash after the file was written');
        }
    });

    $first = app(BackupService::class)->run($connection, BackupTrigger::Scheduled);
    $leftover = $stubborn->allFiles();
    $crash = false;
    Storage::set('backups', $fake);
    $retry = app(BackupService::class)->run($connection, BackupTrigger::Scheduled);
    $again = app(BackupService::class)->run($connection, BackupTrigger::Scheduled);

    expect($first->status)->toBe(BackupRunStatus::Failed)
        ->and($leftover)->toHaveCount(1)
        ->and($retry->status)->toBe(BackupRunStatus::Completed)
        ->and($retry->snapshot_id)->not->toBeNull()
        ->and($again->status)->toBe(BackupRunStatus::Completed)
        ->and($again->snapshot_id)->toBeNull()
        ->and(Snapshot::count())->toBe(1)
        ->and(ListVersion::count())->toBe(1)
        ->and(Storage::disk('backups')->allFiles())->toBe([Snapshot::firstOrFail()->path])
        ->and(Storage::disk('backups')->allFiles())->toBe($leftover);
});

test('refuses to start while another backup of the connection is running and records nothing', function () {
    $provider = ScriptedProvider::register();
    $connection = $provider->connection();
    $lock = app(BackupLock::class)->for($connection);
    $lock->get();

    expect(fn () => app(BackupService::class)->run($connection, BackupTrigger::Manual))
        ->toThrow(BackupInProgressException::class, 'Another backup of this account is already running.');

    expect(BackupRun::count())->toBe(0)
        ->and($provider->tokensUsed)->toBe([]);

    $lock->release();
});

test('lets different connections back up at the same time', function () {
    Storage::fake('backups');
    $provider = ScriptedProvider::register();
    $busy = $provider->connection('busy-token');
    $idle = $provider->connection('idle-token');
    $lock = app(BackupLock::class)->for($busy);
    $lock->get();

    $run = app(BackupService::class)->run($idle, BackupTrigger::Manual);

    expect($run->status)->toBe(BackupRunStatus::Completed)
        ->and($provider->tokensUsed)->toBe(['idle-token']);

    $lock->release();
});

test('releases the connection after a backup, whether it succeeded or failed', function () {
    Storage::fake('backups');
    $provider = ScriptedProvider::register();
    $connection = $provider->connection();
    $provider->failure = new ProviderException('Anica is unavailable.');

    $failed = app(BackupService::class)->run($connection, BackupTrigger::Manual);
    $provider->failure = null;
    $succeeded = app(BackupService::class)->run($connection, BackupTrigger::Manual);

    expect($failed->status)->toBe(BackupRunStatus::Failed)
        ->and($succeeded->status)->toBe(BackupRunStatus::Completed);
});

test('records an attempt as running while it retrieves the list', function () {
    Storage::fake('backups');
    $provider = ScriptedProvider::register();
    $connection = $provider->connection();
    $whileRetrieving = null;
    $provider->whileFetching = function () use (&$whileRetrieving): void {
        $run = BackupRun::sole();
        $whileRetrieving = [$run->trigger, $run->status, $run->finished_at, $run->durationInSeconds()];
    };

    app(BackupService::class)->run($connection, BackupTrigger::Manual);

    expect($whileRetrieving)->toBe([BackupTrigger::Manual, BackupRunStatus::Running, null, null])
        ->and(BackupRun::sole()->status)->toBe(BackupRunStatus::Completed);
});

test('moves the last sync only on success and the last change only on a new version', function () {
    Storage::fake('backups');
    $provider = ScriptedProvider::register();
    $connection = $provider->connection();
    $service = app(BackupService::class);
    $changed = new MediaList([CanonicalEntries::animeEntry(['providerMediaId' => '1', 'episodesWatched' => 4])]);
    $provider->whileFetching = fn () => $this->travel(7)->seconds();
    $history = [];
    $record = function (string $at, BackupTrigger $trigger, ?MediaList $list = null, ?Throwable $failure = null) use ($provider, $service, $connection, &$history): void {
        $this->travelTo($at);
        $provider->list = $list ?? $provider->list;
        $provider->failure = $failure;
        $run = $service->run($connection, $trigger);
        $connection->refresh();
        $history[] = [
            $run->trigger, $run->status, [$run->added_count, $run->removed_count, $run->updated_count],
            $run->snapshot?->version_number, $run->error, $run->durationInSeconds(),
            $connection->last_synced_at->toDateTimeString(), $connection->last_changed_at?->toDateTimeString(),
        ];
    };

    $record('2026-11-27 03:00:00', BackupTrigger::Scheduled, CanonicalEntries::populatedList());
    $record('2026-11-28 03:00:00', BackupTrigger::Manual);
    $record('2026-11-29 03:00:00', BackupTrigger::Scheduled, failure: new ProviderException('Anica could not be reached.'));
    $record('2026-11-30 03:00:00', BackupTrigger::Scheduled, $changed);

    expect($history)->toBe([
        [BackupTrigger::Scheduled, BackupRunStatus::Completed, [2, 0, 0], 1, null, 7, '2026-11-27 03:00:07', '2026-11-27 03:00:07'],
        [BackupTrigger::Manual, BackupRunStatus::Completed, [0, 0, 0], null, null, 7, '2026-11-28 03:00:07', '2026-11-27 03:00:07'],
        [BackupTrigger::Scheduled, BackupRunStatus::Failed, [0, 0, 0], null, 'Anica could not be reached.', 7, '2026-11-28 03:00:07', '2026-11-27 03:00:07'],
        [BackupTrigger::Scheduled, BackupRunStatus::Completed, [0, 1, 1], 2, null, 7, '2026-11-30 03:00:07', '2026-11-30 03:00:07'],
    ]);
});

test('announces how every attempt ended, completed or failed', function (?Throwable $failure, BackupRunStatus $expected) {
    Storage::fake('backups');
    Event::fake([BackupFinished::class]);
    $provider = ScriptedProvider::register();
    $provider->list = CanonicalEntries::populatedList();
    $provider->failure = $failure;
    $connection = $provider->connection();

    $run = app(BackupService::class)->run($connection, BackupTrigger::Manual);

    Event::assertDispatched(BackupFinished::class, fn (BackupFinished $event) => $event->connection->is($connection) && $event->run->is($run) && $event->run->status === $expected);
    Event::assertDispatchedTimes(BackupFinished::class, 1);
})->with([
    'a backup that completed' => [null, BackupRunStatus::Completed],
    'a backup that failed' => [new ProviderException('The provider could not be reached.'), BackupRunStatus::Failed],
]);

test('does not announce an attempt that was refused because another backup is running', function () {
    Storage::fake('backups');
    Event::fake([BackupFinished::class]);
    $provider = ScriptedProvider::register();
    $connection = $provider->connection();
    $lock = app(BackupLock::class)->for($connection);
    $lock->get();

    expect(fn () => app(BackupService::class)->run($connection, BackupTrigger::Manual))->toThrow(BackupInProgressException::class);

    Event::assertNotDispatched(BackupFinished::class);
    $lock->release();
});

test('a backup that ended stays as it ended when whatever responds to it fails', function () {
    Storage::fake('backups');
    Exceptions::fake();
    Event::listen(BackupFinished::class, fn () => throw new RuntimeException('The queue is down.'));
    $provider = ScriptedProvider::register();
    $provider->list = CanonicalEntries::populatedList();
    $connection = $provider->connection();

    $run = app(BackupService::class)->run($connection, BackupTrigger::Manual);

    expect($run->status)->toBe(BackupRunStatus::Completed)
        ->and(Snapshot::query()->count())->toBe(1);
    Exceptions::assertReported(RuntimeException::class);
});

test('reports the outcome of a backup of an Anica account to Anica when reporting is on, and nothing when it is off', function (bool $reporting, ?Throwable $failure, int $sent, ?string $status) {
    Storage::fake('backups');
    Http::preventStrayRequests();
    Http::fake(['api.default.test/v1/anicpy/status' => Http::response([], 200)]);
    app(BackupSettings::class)->saveReportsStatusToAnica($reporting);
    $provider = ScriptedProvider::register('anica');
    $provider->list = CanonicalEntries::populatedList();
    $provider->failure = $failure;
    $connection = $provider->connection('anica-token', ['schedule' => BackupSchedule::Monthly]);
    $connection->credential->update(['scopes' => ['public:read', 'account:read', 'anicpy:status']]);

    app(BackupService::class)->run($connection, BackupTrigger::Manual);

    Http::assertSentCount($sent);

    if ($status !== null) {
        Http::assertSent(fn ($request) => $request->data() === ['status' => $status, 'interval' => 'monthly']);
    }
})->with([
    'reporting on, a backup that completed' => [true, null, 1, 'success'],
    'reporting on, a backup that failed' => [true, new ProviderException('The provider could not be reached.'), 1, 'failed'],
    'reporting off' => [false, null, 0, null],
]);

test('a backup that cannot be reported to Anica still completes', function () {
    Storage::fake('backups');
    Http::fake(['api.default.test/v1/anicpy/status' => Http::response([], 503)]);
    app(BackupSettings::class)->saveReportsStatusToAnica(true);
    $provider = ScriptedProvider::register('anica');
    $provider->list = CanonicalEntries::populatedList();
    $connection = $provider->connection('anica-token');
    $connection->credential->update(['scopes' => ['public:read', 'account:read', 'anicpy:status']]);

    $run = app(BackupService::class)->run($connection, BackupTrigger::Manual);

    expect($run->status)->toBe(BackupRunStatus::Completed)
        ->and($run->error)->toBeNull()
        ->and(Snapshot::query()->count())->toBe(1);
});
