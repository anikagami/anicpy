<?php

use App\Enums\BackupRunStatus;
use App\Enums\BackupTrigger;
use App\Models\BackupRun;
use App\Models\Connection;
use App\Models\Snapshot;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    $this->actingAs(User::factory()->create());
});

test('guests cannot read the history', function () {
    auth()->logout();

    $this->get(route('sync-history.index'))->assertRedirect(route('login'));
});

test('says when nothing has run yet', function () {
    Connection::factory()->create();

    Livewire::test('pages::sync-history.index')
        ->assertSee('No synchronizations have run yet.')
        ->assertDontSeeHtml('data-test="runs"');
});

test('lists each attempt with its account, trigger, times, duration, status and changes', function () {
    $connection = Connection::factory()->create(['username' => 'akira', 'display_name' => 'Main account']);
    BackupRun::factory()->for($connection)->scheduled()->completed()->create([
        'started_at' => '2026-11-27 03:00:00',
        'finished_at' => '2026-11-27 03:02:05',
        'added_count' => 3,
        'removed_count' => 1,
        'updated_count' => 2,
    ]);

    Livewire::test('pages::sync-history.index')
        ->assertSee('Main account')
        ->assertSeeHtml('alt="Anica"')
        ->assertSee('akira')
        ->assertSee('Scheduled')
        ->assertSee('Nov 27, 2026 03:00')
        ->assertSee('Nov 27, 2026 03:02')
        ->assertSee('2m 5s')
        ->assertSee('Completed')
        ->assertSeeHtml('title="3 added, 1 removed, 2 updated"');
});

test('says an attempt that changed nothing changed nothing', function () {
    BackupRun::factory()->completed()->create();

    Livewire::test('pages::sync-history.index')->assertSee('No changes');
});

test('shows why an attempt failed and no changes for it', function () {
    BackupRun::factory()->failed('Anica could not be reached.')->create();

    Livewire::test('pages::sync-history.index')
        ->assertSee('Failed')
        ->assertSeeHtml('data-test="run-error"')
        ->assertSee('Anica could not be reached.')
        ->assertDontSee('No changes');
});

test('shows an attempt that is still running without a duration', function () {
    BackupRun::factory()->create();

    Livewire::test('pages::sync-history.index')
        ->assertSee('Running')
        ->assertSee('Not finished');
});

test('lists the newest attempt first', function () {
    $connection = Connection::factory()->create();
    BackupRun::factory()->for($connection)->completed()->create(['started_at' => now()->subHours(2), 'added_count' => 1]);
    BackupRun::factory()->for($connection)->completed()->create(['started_at' => now()->subHour(), 'added_count' => 2]);
    BackupRun::factory()->for($connection)->completed()->create(['started_at' => now()->subHours(3), 'added_count' => 3]);

    $runs = Livewire::test('pages::sync-history.index')->instance()->runs;

    expect($runs->pluck('added_count')->all())->toBe([2, 1, 3]);
});

test('links an attempt to the snapshot it produced', function () {
    $connection = Connection::factory()->create();
    $snapshot = Snapshot::factory()->for($connection)->create(['version_number' => 4]);
    BackupRun::factory()->for($connection)->completed()->create(['snapshot_id' => $snapshot->id, 'added_count' => 1]);

    Livewire::test('pages::sync-history.index')
        ->assertSeeHtml('data-test="snapshot-link"')
        ->assertSeeHtml('href="'.e(route('snapshots.index', ['connection' => $connection->uuid, 'list' => 'anime', 'version' => 4])).'"')
        ->assertSee('Version 4');
});

test('offers no snapshot link for an attempt that stored none', function () {
    BackupRun::factory()->completed()->create();

    Livewire::test('pages::sync-history.index')->assertDontSeeHtml('data-test="snapshot-link"');
});

test('keeps an attempt in the history after its snapshot is deleted', function () {
    $connection = Connection::factory()->create();
    $snapshot = Snapshot::factory()->for($connection)->create();
    BackupRun::factory()->for($connection)->completed()->create(['snapshot_id' => $snapshot->id, 'added_count' => 7]);
    $snapshot->delete();

    Livewire::test('pages::sync-history.index')
        ->assertSee('+7')
        ->assertDontSeeHtml('data-test="snapshot-link"');
});

test('narrows the history to one account and to one status', function () {
    $akira = Connection::factory()->create(['username' => 'akira']);
    $mika = Connection::factory()->create(['username' => 'mika']);
    BackupRun::factory()->for($akira)->completed()->create(['added_count' => 1]);
    BackupRun::factory()->for($akira)->failed('Akira failed.')->create();
    BackupRun::factory()->for($mika)->completed()->create(['added_count' => 2]);

    $page = Livewire::test('pages::sync-history.index');
    expect($page->instance()->runs->total())->toBe(3);

    $page->set('connection', $akira->uuid);
    expect($page->instance()->runs->total())->toBe(2);

    $page->set('status', BackupRunStatus::Failed->value)->assertSee('Akira failed.');
    expect($page->instance()->runs->total())->toBe(1);

    $page->set('connection', $mika->uuid)->assertSee('No synchronizations match.');
});

test('ignores an account or status that does not exist', function () {
    BackupRun::factory()->completed()->count(2)->create();

    $page = Livewire::test('pages::sync-history.index', ['connection' => 'no-such-connection', 'status' => 'exploded']);

    expect($page->instance()->runs->total())->toBe(2);
});

test('shows twenty-five attempts a page and returns to the first when the filter changes', function () {
    $connection = Connection::factory()->create();
    BackupRun::factory()->for($connection)->completed()->count(30)
        ->sequence(fn ($sequence) => ['started_at' => now()->subMinutes($sequence->index + 1)])
        ->create();

    $page = Livewire::test('pages::sync-history.index');
    expect($page->instance()->runs->items())->toHaveCount(25);

    $page->call('gotoPage', 2);
    expect($page->instance()->runs->items())->toHaveCount(5);

    $page->set('status', 'completed');
    expect($page->instance()->runs->currentPage())->toBe(1);
});

test('records which trigger started each attempt', function () {
    $connection = Connection::factory()->create();
    BackupRun::factory()->for($connection)->completed()->create(['trigger' => BackupTrigger::Manual]);

    Livewire::test('pages::sync-history.index')->assertSee('Manual')->assertDontSee('Scheduled');
});
