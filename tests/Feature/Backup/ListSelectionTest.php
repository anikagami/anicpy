<?php

use App\Backup\ListSelection;
use App\Enums\BackupTrigger;
use App\Enums\MediaType;
use App\Jobs\RunBackup;
use App\Models\Connection;
use App\Models\ListVersion;
use Illuminate\Support\Facades\Queue;

test('offers the kinds of list the provider supplies', function () {
    $selection = app(ListSelection::class);

    expect($selection->available(Connection::factory()->create(['provider' => 'mal'])))->toBe([MediaType::Anime, MediaType::Manga])
        ->and($selection->available(Connection::factory()->create(['provider' => 'anica'])))->toBe([MediaType::Anime])
        ->and($selection->available(Connection::factory()->create(['provider' => 'gone'])))->toBe([MediaType::Anime]);
});

test('starts every connection with its anime list', function () {
    $connection = Connection::factory()->create();

    expect($connection->enabledMediaTypes())->toBe([MediaType::Anime])
        ->and($connection->backsUp(MediaType::Anime))->toBeTrue()
        ->and($connection->backsUp(MediaType::Manga))->toBeFalse();
});

test('switches a list on and queues its first backup right away', function () {
    Queue::fake([RunBackup::class]);
    $connection = Connection::factory()->create(['provider' => 'mal']);

    $switchedOn = app(ListSelection::class)->apply($connection, [MediaType::Anime, MediaType::Manga]);

    expect($switchedOn)->toBe([MediaType::Manga])
        ->and($connection->refresh()->enabledMediaTypes())->toBe([MediaType::Anime, MediaType::Manga]);
    Queue::assertPushed(RunBackup::class, 1);
    Queue::assertPushed(RunBackup::class, fn (RunBackup $job) => $job->account->is($connection) && $job->mediaType === MediaType::Manga && $job->trigger === BackupTrigger::Manual);
});

test('switching a list off only stops its backups and keeps what it stored', function () {
    Queue::fake([RunBackup::class]);
    $connection = Connection::factory()->create(['provider' => 'mal']);
    $version = ListVersion::factory()->for($connection)->create(['media_type' => MediaType::Manga]);
    $connection->ensureList(MediaType::Manga)->update(['current_version_id' => $version->id]);

    $switchedOn = app(ListSelection::class)->apply($connection->refresh(), [MediaType::Anime]);

    $manga = $connection->refresh()->findList(MediaType::Manga);

    expect($switchedOn)->toBe([])
        ->and($connection->enabledMediaTypes())->toBe([MediaType::Anime])
        ->and($manga->enabled)->toBeFalse()
        ->and($manga->current_version_id)->toBe($version->id)
        ->and(ListVersion::query()->count())->toBe(1);
    Queue::assertNothingPushed();
});

test('queues nothing for a list that was already backed up', function () {
    Queue::fake([RunBackup::class]);
    $connection = Connection::factory()->create(['provider' => 'mal']);
    $connection->ensureList(MediaType::Manga);

    $switchedOn = app(ListSelection::class)->apply($connection->refresh(), [MediaType::Anime, MediaType::Manga]);

    expect($switchedOn)->toBe([]);
    Queue::assertNothingPushed();
});

test('queues nothing for an account that is not connected, because its first backup after reconnecting covers every list', function () {
    Queue::fake([RunBackup::class]);
    $connection = Connection::factory()->disconnected()->create(['provider' => 'mal']);

    $switchedOn = app(ListSelection::class)->apply($connection, [MediaType::Anime, MediaType::Manga]);

    expect($switchedOn)->toBe([MediaType::Manga]);
    Queue::assertNothingPushed();
});

test('refuses to back up no list, or a list the provider does not supply', function (array $types) {
    $connection = Connection::factory()->create(['provider' => 'anica']);

    expect(fn () => app(ListSelection::class)->apply($connection, $types))
        ->toThrow(InvalidArgumentException::class, 'Choose at least one list that the provider supplies.');
    expect($connection->refresh()->enabledMediaTypes())->toBe([MediaType::Anime]);
})->with([
    'none' => [[]],
    'one the provider does not supply' => [[MediaType::Anime, MediaType::Manga]],
]);
