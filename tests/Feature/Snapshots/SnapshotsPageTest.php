<?php

use App\Backup\BackupLock;
use App\Models\Connection;
use App\Models\Snapshot;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\Archives;
use Tests\Support\CanonicalEntries;

beforeEach(function () {
    Storage::fake('backups');
    $this->actingAs(User::factory()->create());
});

/**
 * Store one more version of the connection, each one differing from the last by an entry.
 */
function storeVersions(Connection $connection, int $count): void
{
    foreach (range(1, $count) as $number) {
        $entries = array_map(
            fn (int $id): array => ['providerMediaId' => (string) $id, 'title' => "Show {$id}"],
            range(1, $number),
        );

        Archives::store($connection, CanonicalEntries::animeListOf($entries), now()->subDays($count - $number)->toDateTimeString());
    }
}

test('invites the administrator to connect an account when there is none', function () {
    Livewire::test('pages::snapshots.index')
        ->assertSee('No accounts are connected yet')
        ->assertSeeHtml('href="'.route('connections.index').'"');
});

test('says an account has no snapshots yet', function () {
    Connection::factory()->create();

    Livewire::test('pages::snapshots.index')
        ->assertSee('No snapshots have been created for this account yet.')
        ->assertDontSeeHtml('data-test="snapshots"');
});

test('lists the snapshots newest version first with their size, entries and changes', function () {
    $connection = Connection::factory()->create(['username' => 'akira']);
    storeVersions($connection, 3);

    $page = Livewire::test('pages::snapshots.index')
        ->assertSee('3 snapshots')
        ->assertSeeInOrder(['Version 3', 'Version 2', 'Version 1'])
        ->assertSeeInOrder(['+1', '−0', '~0']);

    expect($page->instance()->snapshots->pluck('version_number')->all())->toBe([3, 2, 1])
        ->and($page->instance()->snapshots->first()->entry_count)->toBe(3);
});

test('marks the snapshots of the current and previous versions', function () {
    $connection = Connection::factory()->create();
    storeVersions($connection, 3);

    $page = Livewire::test('pages::snapshots.index');
    $labels = $page->instance()->snapshots->mapWithKeys(fn (Snapshot $snapshot): array => [$snapshot->version_number => $page->instance()->workingVersion($snapshot)])->all();

    expect($labels)->toBe([3 => 'Current', 2 => 'Previous', 1 => null]);
});

test('offers both downloads of a snapshot whose file is present', function () {
    $connection = Connection::factory()->create();
    storeVersions($connection, 1);
    $snapshot = Snapshot::sole();

    Livewire::test('pages::snapshots.index')
        ->assertSeeHtml('href="'.route('snapshots.download', $snapshot).'"')
        ->assertSeeHtml('href="'.route('snapshots.download.json', $snapshot).'"')
        ->assertDontSee('File missing');
});

test('flags a snapshot whose file is gone and offers no download for it', function () {
    $connection = Connection::factory()->create();
    storeVersions($connection, 2);
    Storage::disk('backups')->delete(Snapshot::query()->where('version_number', 2)->sole()->path);

    Livewire::test('pages::snapshots.index')
        ->assertSeeHtml('data-test="file-missing-2"')
        ->assertDontSeeHtml('data-test="file-missing-1"')
        ->assertDontSeeHtml('data-test="download-archive-2"')
        ->assertSeeHtml('data-test="download-archive-1"');
});

test('lists the first account unless another is chosen, never mixing their snapshots', function () {
    $first = Connection::factory()->create(['username' => 'aaa']);
    $second = Connection::factory()->create(['username' => 'zzz']);
    storeVersions($first, 1);
    storeVersions($second, 2);

    Livewire::test('pages::snapshots.index')
        ->assertSet('connection', $first->uuid)
        ->assertSee('1 snapshot')
        ->set('connection', $second->uuid)
        ->assertSee('2 snapshots');

    Livewire::test('pages::snapshots.index', ['connection' => 'no-such-connection'])
        ->assertSet('connection', $first->uuid);
});

test('keeps the snapshots of a disconnected account', function () {
    $connection = Connection::factory()->create();
    storeVersions($connection, 1);
    $connection->update(['status' => 'disconnected']);

    Livewire::test('pages::snapshots.index')
        ->assertSee('Version 1')
        ->assertSeeHtml('data-test="download-archive-1"');
});

test('lists twenty-five snapshots a page', function () {
    $connection = Connection::factory()->create();
    Snapshot::factory()->for($connection)->count(30)
        ->sequence(fn ($sequence) => ['version_number' => $sequence->index + 1])
        ->create();

    $page = Livewire::test('pages::snapshots.index');

    expect($page->instance()->snapshots->items())->toHaveCount(25)
        ->and($page->instance()->snapshots->total())->toBe(30);
});

test('following a link to a version lands on the page that lists it and points it out', function () {
    $connection = Connection::factory()->create();
    Snapshot::factory()->for($connection)->count(30)
        ->sequence(fn ($sequence) => ['version_number' => $sequence->index + 1])
        ->create();

    $page = Livewire::test('pages::snapshots.index', ['connection' => $connection->uuid, 'version' => '2']);

    expect($page->instance()->snapshots->currentPage())->toBe(2)
        ->and($page->instance()->snapshots->pluck('version_number')->all())->toContain(2);
    $page->assertSeeHtml('data-test="snapshot-2"');
});

test('ignores a version that is not a number', function () {
    $connection = Connection::factory()->create();
    Snapshot::factory()->for($connection)->create();

    $page = Livewire::test('pages::snapshots.index', ['version' => 'abc']);

    expect($page->instance()->snapshots->currentPage())->toBe(1);
});

test('deleting a snapshot removes it and its file, and keeps the others', function () {
    $connection = Connection::factory()->create();
    storeVersions($connection, 3);
    $snapshot = Snapshot::query()->where('version_number', 1)->sole();

    Livewire::test('pages::snapshots.index')
        ->assertSeeHtml('data-test="delete-1"')
        ->call('deleteSnapshot', $snapshot->uuid)
        ->assertDispatched('toast-show')
        ->assertDontSeeHtml('data-test="snapshot-1"')
        ->assertSeeHtml('data-test="snapshot-2"')
        ->assertSee('2 snapshots');

    expect(Snapshot::query()->count())->toBe(2)
        ->and(Storage::disk('backups')->exists($snapshot->path))->toBeFalse()
        ->and(Storage::disk('backups')->allFiles())->toHaveCount(2);
});

test('asks for confirmation before deleting, and says more about a working version', function () {
    $connection = Connection::factory()->create();
    storeVersions($connection, 3);

    Livewire::test('pages::snapshots.index')
        ->assertSeeHtml('wire:confirm="Delete version 1? Its file is removed permanently. The synchronization history keeps its record."')
        ->assertSeeHtml('It is the current version: its list stays available in the app')
        ->assertSeeHtml('It is the previous version: its list stays available in the app');
});

test('deleting cannot reach a snapshot of another account', function () {
    $mine = Connection::factory()->create(['username' => 'aaa']);
    $other = Connection::factory()->create(['username' => 'zzz']);
    storeVersions($mine, 1);
    storeVersions($other, 1);
    $foreign = Snapshot::query()->where('connection_id', $other->id)->sole();

    Livewire::test('pages::snapshots.index', ['connection' => $mine->uuid])
        ->call('deleteSnapshot', $foreign->uuid)
        ->assertDispatched('toast-show');

    expect(Snapshot::query()->count())->toBe(2)
        ->and(Storage::disk('backups')->exists($foreign->path))->toBeTrue();
});

test('deleting a snapshot that no longer exists changes nothing', function () {
    $connection = Connection::factory()->create();
    storeVersions($connection, 1);

    Livewire::test('pages::snapshots.index')
        ->call('deleteSnapshot', '00000000-0000-7000-8000-000000000000')
        ->assertDispatched('toast-show');

    expect(Snapshot::query()->count())->toBe(1);
});

test('deleting waits while a backup of the account is running', function () {
    $connection = Connection::factory()->create();
    storeVersions($connection, 2);
    $snapshot = Snapshot::query()->where('version_number', 1)->sole();
    $lock = app(BackupLock::class)->for($connection);
    $lock->get();

    Livewire::test('pages::snapshots.index')
        ->call('deleteSnapshot', $snapshot->uuid)
        ->assertDispatched('toast-show');

    expect(Snapshot::query()->count())->toBe(2);
    $lock->release();
});

test('a snapshot whose file is already gone can still be removed from the list', function () {
    $connection = Connection::factory()->create();
    storeVersions($connection, 2);
    $snapshot = Snapshot::query()->where('version_number', 1)->sole();
    Storage::disk('backups')->delete($snapshot->path);

    Livewire::test('pages::snapshots.index')
        ->assertSeeHtml('data-test="file-missing-1"')
        ->call('deleteSnapshot', $snapshot->uuid)
        ->assertDontSeeHtml('data-test="file-missing-1"');

    expect(Snapshot::query()->count())->toBe(1);
});

test('deleting the last snapshot on a page steps back to the page before', function () {
    $connection = Connection::factory()->create();
    Snapshot::factory()->for($connection)->count(26)
        ->sequence(fn ($sequence) => ['version_number' => $sequence->index + 1])
        ->create();
    $oldest = Snapshot::query()->where('version_number', 1)->sole();

    $page = Livewire::test('pages::snapshots.index')->call('gotoPage', 2);
    expect($page->instance()->snapshots->items())->toHaveCount(1);

    $page->call('deleteSnapshot', $oldest->uuid);

    expect($page->instance()->snapshots->currentPage())->toBe(1)
        ->and($page->instance()->snapshots->items())->toHaveCount(25);
});

test('the lists of the two working versions stay available after their snapshots are deleted', function () {
    $connection = Connection::factory()->create();
    storeVersions($connection, 3);

    $page = Livewire::test('pages::snapshots.index');
    Snapshot::query()->get()->each(fn (Snapshot $snapshot) => $page->call('deleteSnapshot', $snapshot->uuid));

    expect(Snapshot::query()->count())->toBe(0);
    Livewire::test('pages::snapshots.compare')->assertSee('Version 2 to version 3')->assertSee('Show 3');
    Livewire::test('pages::media-list.index')->assertSee('Show 1')->assertSee('Show 3');
});

test('says how long snapshots are kept and offers to delete the ones that have expired', function () {
    $connection = Connection::factory()->create(['retention_keep_last' => 2]);
    storeVersions($connection, 5);

    Livewire::test('pages::snapshots.index')
        ->assertSee('Keeps the latest 2')
        ->assertSeeHtml('data-test="apply-retention"')
        ->assertSee('Delete 3 expired snapshots');
});

test('offers no deletion when nothing is set to expire or nothing has', function () {
    $connection = Connection::factory()->create();
    storeVersions($connection, 5);

    Livewire::test('pages::snapshots.index')
        ->assertSee('Keeps every snapshot')
        ->assertDontSeeHtml('data-test="apply-retention"');

    $connection->update(['retention_keep_last' => 10]);

    Livewire::test('pages::snapshots.index')->assertDontSeeHtml('data-test="apply-retention"');
});

test('applying the retention deletes the expired snapshots and keeps the working versions', function () {
    $connection = Connection::factory()->create(['retention_keep_last' => 1]);
    storeVersions($connection, 5);

    Livewire::test('pages::snapshots.index')
        ->call('applyRetention')
        ->assertDispatched('toast-show')
        ->assertDontSeeHtml('data-test="apply-retention"');

    expect(Snapshot::query()->orderBy('version_number')->pluck('version_number')->all())->toBe([4, 5])
        ->and(Storage::disk('backups')->allFiles())->toHaveCount(2);
});

test('applying the retention waits while a backup of the account is running', function () {
    $connection = Connection::factory()->create(['retention_keep_last' => 1]);
    storeVersions($connection, 5);
    $lock = app(BackupLock::class)->for($connection);
    $lock->get();

    Livewire::test('pages::snapshots.index')->call('applyRetention')->assertDispatched('toast-show');

    expect(Snapshot::query()->count())->toBe(5);
    $lock->release();
});
