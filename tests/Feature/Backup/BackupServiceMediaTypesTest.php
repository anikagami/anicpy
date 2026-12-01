<?php

use App\Backup\BackupRecovery;
use App\Backup\BackupService;
use App\Backup\ConnectionHealth;
use App\Backup\ConnectionRemover;
use App\Backup\SnapshotPruner;
use App\Backup\SnapshotReader;
use App\Enums\BackupRunStatus;
use App\Enums\BackupTrigger;
use App\Enums\MediaType;
use App\Integrations\Data\MediaEntry;
use App\Integrations\Data\MediaList;
use App\Integrations\Exceptions\ProviderException;
use App\Models\Connection;
use App\Models\Snapshot;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CanonicalEntries;
use Tests\Support\ScriptedProvider;

beforeEach(function () {
    Storage::fake('backups');
});

/**
 * Register a provider that supplies anime and manga, with an account that backs up both.
 *
 * @return array{0: ScriptedProvider, 1: Connection}
 */
function accountWithBothLists(): array
{
    $provider = ScriptedProvider::register();
    $provider->mediaTypes = [MediaType::Anime, MediaType::Manga];
    $connection = $provider->connection();
    $connection->ensureList(MediaType::Manga);

    return [$provider, $connection];
}

/**
 * Get a list of entries with the given titles, whose IDs are their positions.
 *
 * @param  list<string>  $titles
 */
function listOf(array $titles, int $episodesWatched = 1): MediaList
{
    return new MediaList(array_map(
        fn (string $title, int $position): MediaEntry => CanonicalEntries::animeEntry([
            'providerMediaId' => (string) ($position + 1),
            'title' => $title,
            'episodesWatched' => $episodesWatched,
        ]),
        $titles,
        array_keys($titles),
    ));
}

test('backs up each kind of list with its own versions, snapshot files and runs', function () {
    $this->travelTo('2026-11-27 03:00:00');
    [$provider, $connection] = accountWithBothLists();
    $provider->list = listOf(['Cowboy Bebop', 'Trigun']);
    $provider->otherLists['manga'] = listOf(['Berserk']);

    $service = app(BackupService::class);
    $anime = $service->run($connection, BackupTrigger::Manual, MediaType::Anime);
    $manga = $service->run($connection, BackupTrigger::Manual, MediaType::Manga);

    $animeSnapshot = Snapshot::query()->where('media_type', MediaType::Anime)->sole();
    $mangaSnapshot = Snapshot::query()->where('media_type', MediaType::Manga)->sole();
    $connection->refresh();

    expect($anime->media_type)->toBe(MediaType::Anime)
        ->and($manga->media_type)->toBe(MediaType::Manga)
        ->and([$anime->status, $manga->status])->toBe([BackupRunStatus::Completed, BackupRunStatus::Completed])
        ->and($provider->typesFetched)->toBe([MediaType::Anime, MediaType::Manga])
        ->and([$animeSnapshot->version_number, $mangaSnapshot->version_number])->toBe([1, 1])
        ->and([$animeSnapshot->entry_count, $mangaSnapshot->entry_count])->toBe([2, 1])
        ->and($animeSnapshot->path)->toBe("scripted/{$connection->uuid}/2026/11/20261127T030000Z-v0001.json.gz")
        ->and($mangaSnapshot->path)->toBe("scripted/{$connection->uuid}/manga/2026/11/20261127T030000Z-v0001.json.gz")
        ->and($connection->ensureList(MediaType::Anime)->currentVersion->entry_count)->toBe(2)
        ->and($connection->ensureList(MediaType::Manga)->currentVersion->entry_count)->toBe(1)
        ->and($connection->ensureList(MediaType::Manga)->last_synced_at->toDateTimeString())->toBe('2026-11-27 03:00:00');
});

test('a change to one list creates no version of the other', function () {
    [$provider, $connection] = accountWithBothLists();
    $provider->list = listOf(['Cowboy Bebop']);
    $provider->otherLists['manga'] = listOf(['Berserk'], episodesWatched: 1);
    $service = app(BackupService::class);
    $service->run($connection, BackupTrigger::Manual, MediaType::Anime);
    $service->run($connection, BackupTrigger::Manual, MediaType::Manga);

    $provider->otherLists['manga'] = listOf(['Berserk'], episodesWatched: 2);
    $anime = $service->run($connection, BackupTrigger::Scheduled, MediaType::Anime);
    $manga = $service->run($connection, BackupTrigger::Scheduled, MediaType::Manga);

    $connection->refresh();

    expect($anime->snapshot_id)->toBeNull()
        ->and($manga->snapshot_id)->not->toBeNull()
        ->and($manga->updated_count)->toBe(1)
        ->and($connection->ensureList(MediaType::Anime)->currentVersion->version_number)->toBe(1)
        ->and($connection->ensureList(MediaType::Manga)->currentVersion->version_number)->toBe(2)
        ->and($connection->ensureList(MediaType::Manga)->previousVersion->version_number)->toBe(1)
        ->and(Snapshot::query()->where('media_type', MediaType::Anime)->count())->toBe(1)
        ->and(Snapshot::query()->where('media_type', MediaType::Manga)->count())->toBe(2);
});

test('writes a manga list under the names a manga has, and reads it back', function () {
    [$provider, $connection] = accountWithBothLists();
    $provider->list = listOf(['Cowboy Bebop']);
    $provider->otherLists['manga'] = listOf(['Berserk']);
    $service = app(BackupService::class);
    $service->run($connection, BackupTrigger::Manual, MediaType::Anime);
    $service->run($connection, BackupTrigger::Manual, MediaType::Manga);
    $reader = app(SnapshotReader::class);

    $anime = Snapshot::query()->where('media_type', MediaType::Anime)->sole();
    $manga = Snapshot::query()->where('media_type', MediaType::Manga)->sole();
    $animeDocument = json_decode($reader->json($anime), true);
    $mangaDocument = json_decode($reader->json($manga), true);

    expect($mangaDocument)->toHaveKey('mangalist')->not->toHaveKey('animelist')
        ->and($mangaDocument['media_type'])->toBe('manga')
        ->and($mangaDocument['mangalist'][0])->toHaveKey('provider_manga_id', '1')->not->toHaveKey('provider_anime_id')
        ->and($animeDocument)->toHaveKey('animelist')->not->toHaveKey('mangalist')
        ->and($animeDocument['media_type'])->toBe('anime')
        ->and($animeDocument['animelist'][0])->toHaveKey('provider_anime_id', '1')
        ->and($reader->list($manga)->contentHash)->toBe($manga->content_hash)
        ->and($reader->list($manga)->entries[0]->title)->toBe('Berserk')
        ->and($reader->list($anime)->contentHash)->toBe($anime->content_hash);
});

test('a failed backup of one list leaves the other as it was, and the account says which one failed', function () {
    [$provider, $connection] = accountWithBothLists();
    $provider->list = listOf(['Cowboy Bebop']);
    $service = app(BackupService::class);
    $service->run($connection, BackupTrigger::Manual, MediaType::Anime);
    $before = $connection->refresh()->ensureList(MediaType::Anime)->only(['current_version_id', 'last_synced_at']);

    $provider->failure = new ProviderException('MyAnimeList could not be reached.');
    $manga = $service->run($connection, BackupTrigger::Scheduled, MediaType::Manga);
    $provider->failure = null;
    $service->run($connection, BackupTrigger::Scheduled, MediaType::Anime);

    $connection->refresh()->load('latestRuns');
    $health = ConnectionHealth::of($connection);

    expect($manga->status)->toBe(BackupRunStatus::Failed)
        ->and($manga->error)->toBe('MyAnimeList could not be reached.')
        ->and($connection->ensureList(MediaType::Manga)->current_version_id)->toBeNull()
        ->and($connection->ensureList(MediaType::Anime)->current_version_id)->toBe($before['current_version_id'])
        ->and($health->needsAttention)->toBeTrue()
        ->and($health->detail)->toBe('Manga: MyAnimeList could not be reached.');
});

test('fails the run of a kind of list the provider does not supply, without asking it for anything', function () {
    $provider = ScriptedProvider::register();
    $connection = $provider->connection();
    $connection->ensureList(MediaType::Manga);

    $run = app(BackupService::class)->run($connection, BackupTrigger::Manual, MediaType::Manga);

    expect($run->status)->toBe(BackupRunStatus::Failed)
        ->and($run->error)->toBe('Scripted does not supply a list of manga.')
        ->and($provider->typesFetched)->toBe([])
        ->and(Snapshot::query()->count())->toBe(0);
});

test('applies the retention to each list on its own', function () {
    [$provider, $connection] = accountWithBothLists();
    $service = app(BackupService::class);

    foreach ([1, 2, 3, 4] as $watched) {
        $provider->list = listOf(['Cowboy Bebop'], $watched);
        $service->run($connection, BackupTrigger::Manual, MediaType::Anime);
    }

    foreach ([1, 2] as $watched) {
        $provider->otherLists['manga'] = listOf(['Berserk'], $watched);
        $service->run($connection, BackupTrigger::Manual, MediaType::Manga);
    }

    $connection->update(['retention_keep_last' => 1]);
    $pruner = app(SnapshotPruner::class);

    expect($pruner->expired($connection)->pluck('version_number')->all())->toBe([1, 2])
        ->and($pruner->expired($connection, MediaType::Anime)->pluck('version_number')->all())->toBe([1, 2])
        ->and($pruner->expired($connection, MediaType::Manga)->all())->toBe([]);

    expect($pruner->prune($connection, MediaType::Anime))->toBe(2)
        ->and(Snapshot::query()->where('media_type', MediaType::Anime)->pluck('version_number')->sort()->values()->all())->toBe([3, 4])
        ->and(Snapshot::query()->where('media_type', MediaType::Manga)->count())->toBe(2);
});

test('cleans up what a backup of a manga list left behind and nothing else', function () {
    [$provider, $connection] = accountWithBothLists();
    $provider->list = listOf(['Cowboy Bebop']);
    $provider->otherLists['manga'] = listOf(['Berserk']);
    $service = app(BackupService::class);
    $service->run($connection, BackupTrigger::Manual, MediaType::Anime);
    $service->run($connection, BackupTrigger::Manual, MediaType::Manga);

    $disk = Storage::disk('backups');
    $directory = "scripted/{$connection->uuid}";
    $disk->put("{$directory}/manga/tmp/leftover.part", 'partial');
    $disk->put("{$directory}/manga/2026/11/20261101T000000Z-v0009.json.gz", 'never indexed');
    $disk->put("{$directory}/tmp/leftover.part", 'partial');

    $report = app(BackupRecovery::class)->recover($connection);

    expect($report->temporaryFiles)->toBe(2)
        ->and($report->unindexedFiles)->toBe(1)
        ->and($disk->allFiles())->toEqualCanonicalizing(Snapshot::query()->pluck('path')->all());
});

test('removing a connection removes the files of every list', function () {
    [$provider, $connection] = accountWithBothLists();
    $provider->list = listOf(['Cowboy Bebop']);
    $provider->otherLists['manga'] = listOf(['Berserk']);
    $service = app(BackupService::class);
    $service->run($connection, BackupTrigger::Manual, MediaType::Anime);
    $service->run($connection, BackupTrigger::Manual, MediaType::Manga);

    expect(Storage::disk('backups')->allFiles())->toHaveCount(2);

    app(ConnectionRemover::class)->remove($connection);

    expect(Storage::disk('backups')->allFiles())->toBe([])
        ->and(Snapshot::query()->count())->toBe(0)
        ->and(Connection::query()->count())->toBe(0);
});
