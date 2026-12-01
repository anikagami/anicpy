<?php

use App\Backup\BackupInProgressException;
use App\Backup\BackupLock;
use App\Backup\BackupSettings;
use App\Backup\DataEraser;
use App\Backup\DisplaySettings;
use App\Backup\SchedulerHeartbeat;
use App\Enums\BackupSchedule;
use App\Enums\ListView;
use App\Models\BackupRun;
use App\Models\Connection;
use App\Models\Credential;
use App\Models\DeviceAuthorization;
use App\Models\ListEntry;
use App\Models\ListVersion;
use App\Models\ProviderConfiguration;
use App\Models\Snapshot;
use App\Models\User;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Archives;
use Tests\Support\CanonicalEntries;

beforeEach(function () {
    Storage::fake('backups');
});

test('deletes every connection with what was stored for it, and the pairings and apps of the providers', function () {
    $first = Connection::factory()->create();
    $second = Connection::factory()->create();
    Credential::factory()->for($first)->create();
    BackupRun::factory()->for($second)->completed()->create();
    $files = [
        Archives::store($first, CanonicalEntries::populatedList(), '2026-11-01 03:00:00')->path,
        Archives::store($second, CanonicalEntries::populatedList(), '2026-11-02 03:00:00')->path,
    ];
    DeviceAuthorization::factory()->create();
    ProviderConfiguration::factory()->oauthApp('mal')->create();
    ProviderConfiguration::factory()->oauthApp('anilist')->create();

    $filesDeleted = app(DataEraser::class)->erase();

    expect($filesDeleted)->toBeTrue()
        ->and(Connection::query()->count())->toBe(0)
        ->and(Credential::query()->count())->toBe(0)
        ->and(BackupRun::query()->count())->toBe(0)
        ->and(Snapshot::query()->count())->toBe(0)
        ->and(ListVersion::query()->count())->toBe(0)
        ->and(ListEntry::query()->count())->toBe(0)
        ->and(DeviceAuthorization::query()->count())->toBe(0)
        ->and(ProviderConfiguration::query()->where('provider', '!=', 'anica')->count())->toBe(0);
    foreach ($files as $path) {
        expect(Storage::disk('backups')->exists($path))->toBeFalse();
    }
});

test('puts the backup and display settings back to their defaults', function () {
    app(BackupSettings::class)->save('Asia/Jakarta', BackupSchedule::Monthly, 12, 365);
    app(BackupSettings::class)->saveReportsStatusToAnica(true);
    app(DisplaySettings::class)->saveListView(ListView::Full);

    app(DataEraser::class)->erase();

    $settings = new BackupSettings;
    expect($settings->timezone())->toBe('UTC')
        ->and($settings->defaultSchedule())->toBe(BackupSchedule::Weekly)
        ->and($settings->defaultKeepLast())->toBe(3)
        ->and($settings->defaultMaxAgeDays())->toBeNull()
        ->and($settings->reportsStatusToAnica())->toBeFalse()
        ->and((new DisplaySettings)->listView())->toBe(ListView::Paginated);
});

test('keeps the Anica configuration, the scheduler heartbeat and the login', function () {
    app(SchedulerHeartbeat::class)->beat();
    $administrator = User::factory()->create();

    app(DataEraser::class)->erase();

    expect(ProviderConfiguration::query()->where('provider', 'anica')->exists())->toBeTrue()
        ->and(app(SchedulerHeartbeat::class)->lastBeatAt())->not->toBeNull();
    $this->assertModelExists($administrator);
});

test('deletes the files that no connection owns', function () {
    Storage::disk('backups')->put('mal/'.fake()->uuid().'/leftover.json.gz', 'left behind by an earlier deletion');

    $filesDeleted = app(DataEraser::class)->erase();

    expect($filesDeleted)->toBeTrue()
        ->and(Storage::disk('backups')->allFiles())->toBe([]);
});

test('stops at a connection whose backup is running, names it, and keeps the rest', function () {
    $removed = Connection::factory()->create();
    $running = Connection::factory()->create(['username' => 'busy-account']);
    $removedFile = Archives::store($removed, CanonicalEntries::populatedList(), '2026-11-01 03:00:00')->path;
    $runningFile = Archives::store($running, CanonicalEntries::populatedList(), '2026-11-02 03:00:00')->path;
    DeviceAuthorization::factory()->create();
    ProviderConfiguration::factory()->oauthApp('mal')->create();
    app(BackupSettings::class)->save('Asia/Jakarta', BackupSchedule::Monthly, 12, 365);
    $lock = app(BackupLock::class)->for($running);
    $lock->get();

    expect(fn () => app(DataEraser::class)->erase())
        ->toThrow(BackupInProgressException::class, 'A backup of busy-account is running, so nothing more was deleted.');

    expect(Connection::query()->pluck('id')->all())->toBe([$running->id])
        ->and(DeviceAuthorization::query()->count())->toBe(1)
        ->and(ProviderConfiguration::query()->where('provider', 'mal')->exists())->toBeTrue()
        ->and((new BackupSettings)->timezone())->toBe('Asia/Jakarta')
        ->and(Storage::disk('backups')->exists($removedFile))->toBeFalse()
        ->and(Storage::disk('backups')->exists($runningFile))->toBeTrue();

    $lock->release();
});

test('reports files that cannot be deleted while everything else is gone', function () {
    Exceptions::fake();
    $disk = Storage::disk('backups');
    $disk->put('mal/'.fake()->uuid().'/leftover.json.gz', 'left behind by an earlier deletion');
    $failing = Mockery::mock($disk)->makePartial();
    $failing->shouldReceive('deleteDirectory')->once()->andThrow(new RuntimeException('The disk is read-only.'));
    Storage::set('backups', $failing);
    ProviderConfiguration::factory()->oauthApp('mal')->create();

    $filesDeleted = app(DataEraser::class)->erase();

    expect($filesDeleted)->toBeFalse()
        ->and(ProviderConfiguration::query()->where('provider', 'mal')->exists())->toBeFalse();
    Exceptions::assertReported(RuntimeException::class);
});
