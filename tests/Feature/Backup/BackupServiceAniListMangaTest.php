<?php

use App\Backup\BackupService;
use App\Backup\SnapshotReader;
use App\Enums\BackupRunStatus;
use App\Enums\BackupTrigger;
use App\Enums\MediaType;
use App\Models\Connection;
use App\Models\Credential;
use App\Models\ListVersion;
use App\Models\Snapshot;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AniListFixtures;

beforeEach(function () {
    Storage::fake('backups');
});

/**
 * Create an AniList account that backs up its manga list, with a token that is accepted.
 */
function aniListMangaAccount(): Connection
{
    $connection = Connection::factory()->create(['provider' => 'anilist', 'provider_user_id' => '4242', 'username' => 'akira']);
    Credential::factory()->for($connection)->create(['token' => 'access-token-1']);
    $connection->ensureList(MediaType::Manga);

    return $connection;
}

/**
 * Make AniList answer the list request with one chunk holding the entries the returned object holds, so that a test can
 * change what AniList answers between backups by replacing them.
 *
 * @param  list<array<string, mixed>>  $entries
 */
function aniListMangaAnswers(array $entries): ArrayObject
{
    $answer = new ArrayObject($entries);

    Http::preventStrayRequests();
    Http::fake(['graphql.anilist.co' => fn (Request $request) => str_contains($request['query'], 'Viewer')
        ? Http::response(AniListFixtures::viewer())
        : Http::response(AniListFixtures::chunk([$answer->getArrayCopy()]))]);

    return $answer;
}

test('archives each manga as the record AniList\'s API gives it, under the names of a manga list', function () {
    $connection = aniListMangaAccount();
    aniListMangaAnswers([AniListFixtures::mangaEntry(30, ['media.title.romaji' => 'Berserk', 'progress' => 120])]);

    $run = app(BackupService::class)->run($connection, BackupTrigger::Manual, MediaType::Manga);

    $snapshot = Snapshot::query()->where('connection_id', $connection->id)->sole();
    $document = json_decode(app(SnapshotReader::class)->json($snapshot), true);

    expect($run->status)->toBe(BackupRunStatus::Completed)
        ->and($document['provider'])->toBe('anilist')
        ->and($document['media_type'])->toBe('manga')
        ->and($document)->not->toHaveKey('animelist')
        ->and($document['mangalist'])->toHaveCount(1)
        ->and($document['mangalist'][0])->toHaveKey('provider_manga_id', '30')
        ->and($document['mangalist'][0])->toMatchArray([
            'chapters' => 40,
            'volumes' => 5,
            'status' => 'CURRENT',
            'progress' => 120,
            'progressVolumes' => 2,
            'customLists' => ['Art', 'Favorites'],
        ]);
});

test('stores a new version when only the custom lists a manga is in change, and none when only its details do', function () {
    $connection = aniListMangaAccount();
    $answer = aniListMangaAnswers([AniListFixtures::mangaEntry(30)]);
    $service = app(BackupService::class);
    $versions = fn (): int => ListVersion::query()->where('connection_id', $connection->id)->count();

    $service->run($connection, BackupTrigger::Manual, MediaType::Manga);
    $answer->exchangeArray([AniListFixtures::mangaEntry(30, ['media.chapters' => 41, 'media.title.romaji' => 'Renamed', 'updatedAt' => 1830000000])]);
    $service->run($connection, BackupTrigger::Manual, MediaType::Manga);
    $afterDetailsChanged = $versions();
    $answer->exchangeArray([AniListFixtures::mangaEntry(30, ['customLists' => ['Favorites' => true, 'Read later' => true, 'Art' => true]])]);
    $service->run($connection, BackupTrigger::Manual, MediaType::Manga);

    expect($afterDetailsChanged)->toBe(1)
        ->and($versions())->toBe(2);
});
