<?php

use App\Backup\BackupService;
use App\Backup\SnapshotReader;
use App\Enums\BackupRunStatus;
use App\Enums\BackupTrigger;
use App\Models\Connection;
use App\Models\Credential;
use App\Models\Snapshot;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MyAnimeListFixtures;

beforeEach(function () {
    Storage::fake('backups');
    Http::preventStrayRequests();
});

/**
 * Create a MyAnimeList account with a token that does not need renewing.
 */
function myAnimeListAccount(): Connection
{
    $connection = Connection::factory()->create(['provider' => 'mal', 'provider_user_id' => '4242', 'username' => 'akira']);
    Credential::factory()->for($connection)->create(['token' => 'access-token-1']);

    return $connection;
}

/**
 * Make MyAnimeList answer the list request with one page of the entries the returned object holds, so that a test
 * can change what MyAnimeList answers between backups by replacing them.
 *
 * @param  list<array<string, mixed>>  $entries
 */
function myAnimeListAnswers(array $entries): ArrayObject
{
    $answer = new ArrayObject($entries);

    Http::fake(['api.myanimelist.net/v2/users/@me/animelist*' => fn () => Http::response(MyAnimeListFixtures::listPage($answer->getArrayCopy()))]);

    return $answer;
}

test('archives each entry as the record MyAnimeList\'s API gives it, with its tags, priority and rewatch details', function () {
    $connection = myAnimeListAccount();
    myAnimeListAnswers([MyAnimeListFixtures::entry(20, ['node.title' => 'Naruto', 'list_status.status' => 'watching', 'list_status.num_episodes_watched' => 120])]);

    $run = app(BackupService::class)->run($connection, BackupTrigger::Manual);

    $document = json_decode(app(SnapshotReader::class)->json(Snapshot::where('connection_id', $connection->id)->sole()), true);

    expect($run->status)->toBe(BackupRunStatus::Completed)
        ->and($document['provider'])->toBe('mal')
        ->and($document['animelist'])->toBe([[
            'provider_anime_id' => '20',
            'title' => 'Naruto',
            'alternative_titles' => ['synonyms' => [], 'en' => 'Anime 20 English', 'ja' => 'アニメ 20'],
            'media_type' => 'tv',
            'num_episodes' => 12,
            'nsfw' => 'white',
            'status' => 'watching',
            'score' => 8,
            'num_episodes_watched' => 120,
            'is_rewatching' => false,
            'num_times_rewatched' => 1,
            'priority' => 2,
            'rewatch_value' => 4,
            'tags' => ['comfort', 'favorite'],
            'comments' => 'Loved it',
            'start_date' => '2026-01-05',
            'finish_date' => '2026-03-20',
            'updated_at' => '2026-11-01T10:00:00+00:00',
        ]]);
});

test('stores a new version when only a tag, the priority or the rewatch details change', function (array $overrides) {
    $connection = myAnimeListAccount();
    $answer = myAnimeListAnswers([MyAnimeListFixtures::entry(20)]);
    $service = app(BackupService::class);
    $service->run($connection, BackupTrigger::Scheduled);

    $answer->exchangeArray([MyAnimeListFixtures::entry(20, $overrides)]);
    $run = $service->run($connection, BackupTrigger::Scheduled);

    expect($run->snapshot_id)->not->toBeNull()
        ->and($run->updated_count)->toBe(1)
        ->and($connection->refresh()->ensureList()->currentVersion->version_number)->toBe(2);
})->with([
    'a tag' => [['list_status.tags' => ['favorite', 'comfort', 'classic']]],
    'the priority' => [['list_status.priority' => 0]],
    'the rewatch value' => [['list_status.rewatch_value' => 5]],
    'the rewatch count' => [['list_status.num_times_rewatched' => 2]],
    'rewatching now' => [['list_status.is_rewatching' => true]],
]);

test('stores nothing when only the time MyAnimeList updated an entry or the details of the anime changed', function () {
    $connection = myAnimeListAccount();
    $answer = myAnimeListAnswers([MyAnimeListFixtures::entry(20)]);
    $service = app(BackupService::class);
    $service->run($connection, BackupTrigger::Scheduled);

    $answer->exchangeArray([MyAnimeListFixtures::entry(20, [
        'list_status.updated_at' => '2026-12-31T00:00:00+00:00',
        'node.num_episodes' => 24,
        'node.media_type' => 'movie',
    ])]);
    $run = $service->run($connection, BackupTrigger::Scheduled);

    expect($run->status)->toBe(BackupRunStatus::Completed)
        ->and($run->snapshot_id)->toBeNull()
        ->and($connection->refresh()->ensureList()->currentVersion->version_number)->toBe(1);
});

test('reads the archive back as the same list the database holds', function () {
    $connection = myAnimeListAccount();
    myAnimeListAnswers([MyAnimeListFixtures::entry(20), MyAnimeListFixtures::entry(21, ['list_status.tags' => []])]);
    app(BackupService::class)->run($connection, BackupTrigger::Manual);

    $snapshot = Snapshot::where('connection_id', $connection->id)->sole();

    expect(app(SnapshotReader::class)->list($snapshot)->contentHash)->toBe($snapshot->content_hash)
        ->and($snapshot->content_hash)->toBe($connection->refresh()->ensureList()->currentVersion->content_hash);
});
