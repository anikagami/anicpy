<?php

use App\Backup\BackupService;
use App\Enums\BackupRunStatus;
use App\Enums\BackupTrigger;
use App\Models\BackupRun;
use App\Models\Connection;
use App\Models\Credential;
use App\Models\ListEntry;
use App\Models\ListVersion;
use App\Models\Snapshot;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Tests\Support\AnicaFixtures;

beforeEach(function () {
    config()->set('integrations.anica.api_url', 'https://api.configured.test/v9');
    Storage::fake('backups');
});

/**
 * Create an Anica account whose access token is good for a week.
 */
function anicaAccountWithToken(string $token = 'access-token'): Connection
{
    $connection = Connection::factory()->create(['provider' => 'anica']);
    Credential::factory()->for($connection)->create(['token' => $token, 'refresh_token' => 'refresh-token']);

    return $connection;
}

/**
 * Fake the list endpoint with the pages of a variable, keyed by page number, so that a test can change what Anica
 * answers between backups. A page is the body of a 200 response, a ready-made response such as an error, or a closure
 * that makes one.
 *
 * @param  array<int, mixed>  $pages
 */
function fakeAnicaListEndpoint(array &$pages): void
{
    Http::preventStrayRequests();
    Http::fake(['api.configured.test/v9/me/animelist*' => function (Request $request) use (&$pages) {
        $page = $pages[(int) AnicaFixtures::query($request)['page']];

        return match (true) {
            $page instanceof Closure => $page(),
            is_array($page) => Http::response($page),
            default => $page,
        };
    }]);
}

/**
 * Get the pages of a list of three anime that Anica serves two at a time.
 *
 * @return array<int, array<string, mixed>>
 */
function threeAnimeInTwoPages(): array
{
    return [
        1 => AnicaFixtures::listResponse([AnicaFixtures::entryFor(1), AnicaFixtures::entryFor(2)], page: 1, lastPage: 2, total: 3),
        2 => AnicaFixtures::listResponse([AnicaFixtures::entryFor(3)], page: 2, lastPage: 2, total: 3),
    ];
}

test('a verified empty list after a populated one records the removal of every entry', function () {
    $pages = threeAnimeInTwoPages();
    fakeAnicaListEndpoint($pages);
    $connection = anicaAccountWithToken();
    app(BackupService::class)->run($connection, BackupTrigger::Scheduled);
    $pages = [1 => AnicaFixtures::listResponse([], page: 1, lastPage: 1, total: 0)];

    $run = app(BackupService::class)->run($connection, BackupTrigger::Scheduled);

    $connection->refresh();

    expect($run->status)->toBe(BackupRunStatus::Completed)
        ->and([$run->added_count, $run->removed_count, $run->updated_count])->toBe([0, 3, 0])
        ->and($connection->ensureList()->currentVersion->version_number)->toBe(2)
        ->and($connection->ensureList()->currentVersion->entry_count)->toBe(0)
        ->and($connection->ensureList()->currentVersion->entries()->count())->toBe(0)
        ->and($connection->ensureList()->previousVersion->version_number)->toBe(1)
        ->and($connection->ensureList()->previousVersion->entries()->count())->toBe(3)
        ->and(Snapshot::where('version_number', 2)->sole()->entry_count)->toBe(0);
});

test('a last page that fails or does not complete the list records no removals and promotes nothing', function (Closure $lastPage) {
    $pages = threeAnimeInTwoPages();
    fakeAnicaListEndpoint($pages);
    $connection = anicaAccountWithToken();
    app(BackupService::class)->run($connection, BackupTrigger::Scheduled);
    $committed = $connection->refresh()->only(['last_synced_at', 'last_changed_at']) + $connection->ensureList()->only(['current_version_id', 'previous_version_id']);
    $this->travel(1)->day();
    $pages[2] = $lastPage();

    $run = app(BackupService::class)->run($connection, BackupTrigger::Scheduled);

    expect($run->status)->toBe(BackupRunStatus::Failed)
        ->and($run->snapshot_id)->toBeNull()
        ->and([$run->added_count, $run->removed_count, $run->updated_count])->toBe([0, 0, 0])
        ->and($connection->refresh()->only(['last_synced_at', 'last_changed_at']) + $connection->ensureList()->only(['current_version_id', 'previous_version_id']))->toEqual($committed)
        ->and(ListVersion::pluck('version_number')->all())->toBe([1])
        ->and(ListEntry::count())->toBe(3)
        ->and(Snapshot::count())->toBe(1)
        ->and(Storage::disk('backups')->allFiles())->toHaveCount(1)
        ->and(BackupRun::where('status', BackupRunStatus::Completed)->count())->toBe(1);
})->with([
    'a server error' => [fn () => Http::response('<html>gateway error</html>', 500)],
    'entries that do not add up to the total' => [fn () => AnicaFixtures::listResponse([], page: 2, lastPage: 2, total: 3)],
    'a last page that is not the last page it claims' => [fn () => AnicaFixtures::listResponse([AnicaFixtures::entryFor(3)], page: 2, lastPage: 3, total: 3)],
]);

test('backs up a list of every status across pages, with the includes and no status filter on every request', function () {
    $pages = [
        1 => AnicaFixtures::listResponse([AnicaFixtures::entryFor(1, ['status' => 'planning']), AnicaFixtures::entryFor(2, ['status' => 'watching'])], page: 1, lastPage: 3, total: 5),
        2 => AnicaFixtures::listResponse([AnicaFixtures::entryFor(3, ['status' => 'on_hold']), AnicaFixtures::entryFor(4, ['status' => 'completed'])], page: 2, lastPage: 3, total: 5),
        3 => AnicaFixtures::listResponse([AnicaFixtures::entryFor(5, ['status' => 'dropped'])], page: 3, lastPage: 3, total: 5),
    ];
    fakeAnicaListEndpoint($pages);
    $connection = anicaAccountWithToken('token-of-this-account');

    $run = app(BackupService::class)->run($connection, BackupTrigger::Manual);

    expect($run->status)->toBe(BackupRunStatus::Completed)
        ->and($connection->refresh()->ensureList()->currentVersion->entries()->orderBy('provider_media_id')->get()->mapWithKeys(fn (ListEntry $entry) => [$entry->provider_media_id => $entry->field('status')])->all())
        ->toBe(['1' => 'planning', '2' => 'watching', '3' => 'on_hold', '4' => 'completed', '5' => 'dropped']);
    expect(Http::recorded()->map(fn (array $pair) => AnicaFixtures::query($pair[0]))->all())->toBe([
        ['page' => '1', 'per_page' => '500', 'include' => 'reminder,note'],
        ['page' => '2', 'per_page' => '500', 'include' => 'reminder,note'],
        ['page' => '3', 'per_page' => '500', 'include' => 'reminder,note'],
    ]);
    Http::assertSent(fn (Request $request) => $request->header('Authorization') === ['Bearer token-of-this-account']);
});

test('a note-only or reminder-only edit at Anica creates a new version', function (array $edit) {
    $pages = [
        1 => AnicaFixtures::listResponse([AnicaFixtures::entryFor(1), AnicaFixtures::entryFor(2)], page: 1, lastPage: 2, total: 3),
        2 => AnicaFixtures::listResponse([AnicaFixtures::entryFor(3)], page: 2, lastPage: 2, total: 3),
    ];
    fakeAnicaListEndpoint($pages);
    $connection = anicaAccountWithToken();
    app(BackupService::class)->run($connection, BackupTrigger::Scheduled);
    $pages[2] = AnicaFixtures::listResponse([AnicaFixtures::entryFor(3, $edit)], page: 2, lastPage: 2, total: 3);

    $run = app(BackupService::class)->run($connection, BackupTrigger::Scheduled);

    $connection->refresh();

    expect($run->status)->toBe(BackupRunStatus::Completed)
        ->and([$run->added_count, $run->removed_count, $run->updated_count])->toBe([0, 0, 1])
        ->and($run->snapshot_id)->not->toBeNull()
        ->and($connection->ensureList()->currentVersion->version_number)->toBe(2)
        ->and($connection->ensureList()->previousVersion->version_number)->toBe(1)
        ->and($connection->ensureList()->currentVersion->entries()->where('provider_media_id', '3')->sole()->entry_hash)
        ->not->toBe($connection->ensureList()->previousVersion->entries()->where('provider_media_id', '3')->sole()->entry_hash)
        ->and($connection->ensureList()->currentVersion->entries()->whereIn('provider_media_id', ['1', '2'])->pluck('entry_hash')->sort()->values()->all())
        ->toBe($connection->ensureList()->previousVersion->entries()->whereIn('provider_media_id', ['1', '2'])->pluck('entry_hash')->sort()->values()->all());
})->with([
    'a note edited' => [['note.body' => 'Finished the second season']],
    'a note removed' => [['note' => null]],
    'a reminder date moved' => [['reminder.remind_at' => '2027-01-15T09:00:00.000000Z']],
    'a reminder set to fire when finished' => [['reminder.when_finished' => true]],
]);

test('a 429 that keeps coming on a later page cannot promote a partial list', function () {
    Sleep::fake();
    $pages = threeAnimeInTwoPages();
    fakeAnicaListEndpoint($pages);
    $connection = anicaAccountWithToken();
    app(BackupService::class)->run($connection, BackupTrigger::Scheduled);
    $this->travel(1)->day();
    $pages[2] = fn () => Http::response([], 429, ['Retry-After' => '1']);

    $run = app(BackupService::class)->run($connection, BackupTrigger::Scheduled);

    expect($run->status)->toBe(BackupRunStatus::Failed)
        ->and($run->error)->toBe('Anica is rate limiting requests. Try again later.')
        ->and([$run->added_count, $run->removed_count, $run->updated_count])->toBe([0, 0, 0])
        ->and(ListVersion::pluck('version_number')->all())->toBe([1])
        ->and(ListEntry::count())->toBe(3)
        ->and(Snapshot::count())->toBe(1)
        ->and($connection->refresh()->ensureList()->currentVersion->version_number)->toBe(1);
});

test('a 429 on a later page is waited out and the whole list is still read', function () {
    Sleep::fake();
    $pages = threeAnimeInTwoPages();
    fakeAnicaListEndpoint($pages);
    $connection = anicaAccountWithToken();
    app(BackupService::class)->run($connection, BackupTrigger::Scheduled);
    $attempts = 0;
    $lastPage = threeAnimeInTwoPages()[2];
    $pages[2] = function () use (&$attempts, $lastPage) {
        return ++$attempts === 1 ? Http::response([], 429, ['Retry-After' => '2']) : Http::response($lastPage);
    };

    $run = app(BackupService::class)->run($connection, BackupTrigger::Scheduled);

    expect($run->status)->toBe(BackupRunStatus::Completed)
        ->and([$run->added_count, $run->removed_count, $run->updated_count])->toBe([0, 0, 0])
        ->and($attempts)->toBe(2)
        ->and(ListVersion::pluck('version_number')->all())->toBe([1]);
    Sleep::assertSequence([Sleep::for(2)->seconds()]);
});
