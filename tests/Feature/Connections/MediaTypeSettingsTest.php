<?php

use App\Enums\BackupTrigger;
use App\Enums\MediaType;
use App\Jobs\RunBackup;
use App\Models\Connection;
use App\Models\ListVersion;
use App\Models\Snapshot;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

test('offers the lists to back up for a provider that supplies more than one, with the ones backed up checked', function () {
    $connection = Connection::factory()->create(['provider' => 'mal']);

    Livewire::test('pages::connections.index')
        ->call('edit', $connection->uuid)
        ->assertSet('mediaTypes', ['anime'])
        ->assertSeeHtml('data-test="media-types"')
        ->assertSeeHtml('data-test="media-type-anime"')
        ->assertSeeHtml('data-test="media-type-manga"');
});

test('does not offer a choice of lists for a provider that supplies only anime', function () {
    $connection = Connection::factory()->create(['provider' => 'anica']);

    Livewire::test('pages::connections.index')
        ->call('edit', $connection->uuid)
        ->assertDontSeeHtml('data-test="media-types"');
});

test('saves the lists to back up and queues the first backup of one that was switched on', function () {
    Queue::fake([RunBackup::class]);
    $connection = Connection::factory()->create(['provider' => 'mal']);

    Livewire::test('pages::connections.index')
        ->call('edit', $connection->uuid)
        ->set('mediaTypes', ['anime', 'manga'])
        ->call('saveSettings')
        ->assertHasNoErrors()
        ->assertDispatched('modal-close');

    expect($connection->refresh()->enabledMediaTypes())->toBe([MediaType::Anime, MediaType::Manga]);
    Queue::assertPushed(RunBackup::class, 1);
    Queue::assertPushed(RunBackup::class, fn (RunBackup $job) => $job->mediaType === MediaType::Manga && $job->trigger === BackupTrigger::Manual);
});

test('renaming an account does not queue a backup', function () {
    Queue::fake([RunBackup::class]);
    $connection = Connection::factory()->create(['provider' => 'mal']);

    Livewire::test('pages::connections.index')
        ->call('edit', $connection->uuid)
        ->set('displayName', 'Main')
        ->call('saveSettings')
        ->assertHasNoErrors();

    expect($connection->refresh()->display_name)->toBe('Main');
    Queue::assertNothingPushed();
});

test('requires at least one list to be backed up', function () {
    Queue::fake([RunBackup::class]);
    $connection = Connection::factory()->create(['provider' => 'mal']);

    Livewire::test('pages::connections.index')
        ->call('edit', $connection->uuid)
        ->set('displayName', 'Not saved')
        ->set('mediaTypes', [])
        ->call('saveSettings')
        ->assertHasErrors(['mediaTypes' => 'required']);

    expect($connection->refresh()->enabledMediaTypes())->toBe([MediaType::Anime])
        ->and($connection->display_name)->toBeNull();
});

test('refuses a list the provider does not supply', function () {
    $connection = Connection::factory()->create(['provider' => 'anica']);

    Livewire::test('pages::connections.index')
        ->call('edit', $connection->uuid)
        ->set('mediaTypes', ['anime', 'manga'])
        ->call('saveSettings')
        ->assertHasErrors('mediaTypes.1');

    expect($connection->refresh()->enabledMediaTypes())->toBe([MediaType::Anime]);
});

test('switching a list off keeps its snapshots and stops backing it up', function () {
    Queue::fake([RunBackup::class]);
    $connection = Connection::factory()->create(['provider' => 'mal']);
    $version = ListVersion::factory()->for($connection)->create(['media_type' => MediaType::Manga]);
    $connection->ensureList(MediaType::Manga)->update(['current_version_id' => $version->id]);
    Snapshot::factory()->for($connection)->create(['media_type' => MediaType::Manga]);

    Livewire::test('pages::connections.index')
        ->call('edit', $connection->uuid)
        ->assertSet('mediaTypes', ['anime', 'manga'])
        ->set('mediaTypes', ['anime'])
        ->call('saveSettings')
        ->assertHasNoErrors();

    expect($connection->refresh()->enabledMediaTypes())->toBe([MediaType::Anime])
        ->and(Snapshot::query()->where('media_type', MediaType::Manga)->count())->toBe(1);
    Queue::assertNothingPushed();
});

test('shows which lists an account backs up only when it backs up more than one', function () {
    $both = Connection::factory()->create(['provider' => 'mal', 'username' => 'both']);
    $both->ensureList(MediaType::Manga);
    $single = Connection::factory()->create(['provider' => 'mal', 'username' => 'single']);

    Livewire::test('pages::connections.index')
        ->assertSeeHtml('data-test="lists-'.$both->uuid.'"')
        ->assertDontSeeHtml('data-test="lists-'.$single->uuid.'"');
});
