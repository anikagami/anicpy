<?php

use App\Backup\BackupPlanner;
use App\Enums\BackupDecision;
use App\Integrations\Data\MediaList;
use App\Models\BackupRun;
use App\Models\Connection;
use App\Models\ListEntry;
use App\Models\ListVersion;
use App\Models\Snapshot;
use Carbon\CarbonImmutable;
use Tests\Support\CanonicalEntries;
use Tests\Support\StoredVersions;

test('plans the first list of a connection as version 1', function () {
    $connection = Connection::factory()->create();

    $plan = app(BackupPlanner::class)->plan($connection, CanonicalEntries::populatedList());

    expect($plan->decision)->toBe(BackupDecision::Initial)
        ->and($plan->versionNumber)->toBe(1)
        ->and($plan->createsVersion())->toBeTrue()
        ->and($plan->candidate)->toHaveCount(2);
});

test('plans a verified empty list as version 1 as well', function () {
    $connection = Connection::factory()->create();

    $plan = app(BackupPlanner::class)->plan($connection, new MediaList);

    expect($plan->decision)->toBe(BackupDecision::Initial)
        ->and($plan->versionNumber)->toBe(1)
        ->and($plan->candidate)->toHaveCount(0);
});

test('plans a list with the personal content of the current version as unchanged', function () {
    $connection = Connection::factory()->create();
    $version = StoredVersions::store($connection, CanonicalEntries::populatedList(), 3);
    $connection->ensureList()->update(['current_version_id' => $version->id]);

    $plan = app(BackupPlanner::class)->plan($connection, CanonicalEntries::populatedList());

    expect($plan->decision)->toBe(BackupDecision::Unchanged)
        ->and($plan->versionNumber)->toBeNull()
        ->and($plan->createsVersion())->toBeFalse();
});

test('plans a reordered list and edits to the details of an anime as unchanged', function () {
    $connection = Connection::factory()->create();
    $version = StoredVersions::store($connection, CanonicalEntries::populatedList(), 1);
    $connection->ensureList()->update(['current_version_id' => $version->id]);

    $reordered = new MediaList([
        CanonicalEntries::animeEntry(['providerMediaId' => '2', 'title' => 'Trigun (Remastered)', 'episodesTotal' => 30, 'status' => 'completed', 'score' => 9.25, 'episodesWatched' => 26, 'startedAt' => CarbonImmutable::parse('2026-01-05', 'UTC'), 'completedAt' => CarbonImmutable::parse('2026-02-14', 'UTC'), 'notes' => null, 'watchedEpisodeNumbers' => [16, 13, 15], 'reminder' => null]),
        CanonicalEntries::animeEntry(['providerMediaId' => '1', 'airingStatus' => 'airing']),
    ]);

    $plan = app(BackupPlanner::class)->plan($connection, $reordered);

    expect($plan->decision)->toBe(BackupDecision::Unchanged);
});

test('plans a different list as the version after the current one', function () {
    $connection = Connection::factory()->create();
    $version = StoredVersions::store($connection, CanonicalEntries::populatedList(), 7);
    $connection->ensureList()->update(['current_version_id' => $version->id]);

    $plan = app(BackupPlanner::class)->plan($connection, new MediaList([CanonicalEntries::animeEntry(['providerMediaId' => '1', 'episodesWatched' => 4])]));

    expect($plan->decision)->toBe(BackupDecision::Changed)
        ->and($plan->versionNumber)->toBe(8)
        ->and($plan->createsVersion())->toBeTrue();
});

test('compares only with the current version, so a return to earlier content is a new version', function () {
    $connection = Connection::factory()->create();
    $first = StoredVersions::store($connection, CanonicalEntries::populatedList(), 1);
    $second = StoredVersions::store($connection, new MediaList([CanonicalEntries::animeEntry(['providerMediaId' => '1', 'episodesWatched' => 4])]), 2);
    $connection->ensureList()->update(['previous_version_id' => $first->id, 'current_version_id' => $second->id]);

    $plan = app(BackupPlanner::class)->plan($connection, CanonicalEntries::populatedList());

    expect($plan->decision)->toBe(BackupDecision::Changed)
        ->and($plan->versionNumber)->toBe(3);
});

test('recognizes the content of a current version that was stored under an older format', function () {
    $connection = Connection::factory()->create();
    $version = StoredVersions::store($connection, CanonicalEntries::populatedList(), 1);
    $version->update(['hash_format_version' => 0, 'content_hash' => str_repeat('0', 64)]);
    $connection->ensureList()->update(['current_version_id' => $version->id]);

    $unchanged = app(BackupPlanner::class)->plan($connection, CanonicalEntries::populatedList());
    $changed = app(BackupPlanner::class)->plan($connection, new MediaList);

    expect($unchanged->decision)->toBe(BackupDecision::Unchanged)
        ->and($changed->decision)->toBe(BackupDecision::Changed)
        ->and($changed->versionNumber)->toBe(2);
});

test('stores nothing while planning', function () {
    $connection = Connection::factory()->create();
    $version = StoredVersions::store($connection, CanonicalEntries::populatedList(), 1);
    $connection->ensureList()->update(['current_version_id' => $version->id]);

    app(BackupPlanner::class)->plan($connection, new MediaList);

    expect(ListVersion::count())->toBe(1)
        ->and(ListEntry::count())->toBe(2)
        ->and(Snapshot::count())->toBe(0)
        ->and(BackupRun::count())->toBe(0)
        ->and($connection->fresh()->ensureList()->current_version_id)->toBe($version->id);
});

test('counts every entry of the first version as added', function () {
    $connection = Connection::factory()->create();

    $plan = app(BackupPlanner::class)->plan($connection, CanonicalEntries::populatedList());

    expect($plan->changes->summary())->toBe(['added' => 2, 'removed' => 0, 'updated' => 0])
        ->and(array_map(fn ($entry) => $entry->providerMediaId, $plan->changes->added))->toBe(['1', '2']);
});

test('counts nothing for the first version when the verified list is empty', function () {
    $plan = app(BackupPlanner::class)->plan(Connection::factory()->create(), new MediaList);

    expect($plan->decision)->toBe(BackupDecision::Initial)
        ->and($plan->changes->summary())->toBe(['added' => 0, 'removed' => 0, 'updated' => 0]);
});

test('counts the entries added, removed and updated against the current version', function () {
    $connection = Connection::factory()->create();
    $version = StoredVersions::store($connection, new MediaList([
        CanonicalEntries::animeEntry(['providerMediaId' => '1']),
        CanonicalEntries::animeEntry(['providerMediaId' => '2']),
        CanonicalEntries::animeEntry(['providerMediaId' => '3']),
    ]), 4);
    $connection->ensureList()->update(['current_version_id' => $version->id]);

    $plan = app(BackupPlanner::class)->plan($connection, new MediaList([
        CanonicalEntries::animeEntry(['providerMediaId' => '1']),
        CanonicalEntries::animeEntry(['providerMediaId' => '3', 'status' => 'completed']),
        CanonicalEntries::animeEntry(['providerMediaId' => '4']),
        CanonicalEntries::animeEntry(['providerMediaId' => '5']),
    ]));

    expect($plan->decision)->toBe(BackupDecision::Changed)
        ->and($plan->versionNumber)->toBe(5)
        ->and($plan->changes->summary())->toBe(['added' => 2, 'removed' => 1, 'updated' => 1])
        ->and($plan->changes->removed[0]->providerMediaId)->toBe('2')
        ->and($plan->changes->updated[0]->providerMediaId)->toBe('3')
        ->and(CanonicalEntries::changedFields($plan->changes))->toBe(['status' => ['before' => 'watching', 'after' => 'completed']]);
});

test('records the removal of every entry when a verified empty list follows a populated one', function () {
    $connection = Connection::factory()->create();
    $version = StoredVersions::store($connection, CanonicalEntries::populatedList(), 1);
    $connection->ensureList()->update(['current_version_id' => $version->id]);

    $plan = app(BackupPlanner::class)->plan($connection, new MediaList);

    expect($plan->decision)->toBe(BackupDecision::Changed)
        ->and($plan->versionNumber)->toBe(2)
        ->and($plan->changes->summary())->toBe(['added' => 0, 'removed' => 2, 'updated' => 0]);
});

test('counts a return to earlier content as the changes since the current version', function () {
    $connection = Connection::factory()->create();
    $first = StoredVersions::store($connection, CanonicalEntries::populatedList(), 1);
    $second = StoredVersions::store($connection, new MediaList([
        CanonicalEntries::animeEntry(['providerMediaId' => '1', 'episodesWatched' => 4]),
    ]), 2);
    $connection->ensureList()->update(['previous_version_id' => $first->id, 'current_version_id' => $second->id]);

    $plan = app(BackupPlanner::class)->plan($connection, CanonicalEntries::populatedList());

    expect($plan->changes->summary())->toBe(['added' => 1, 'removed' => 0, 'updated' => 1]);
});

test('has no changes to report when the list is unchanged', function () {
    $connection = Connection::factory()->create();
    $version = StoredVersions::store($connection, CanonicalEntries::populatedList(), 1);
    $connection->ensureList()->update(['current_version_id' => $version->id]);

    $plan = app(BackupPlanner::class)->plan($connection, CanonicalEntries::populatedList());

    expect($plan->changes->isEmpty())->toBeTrue();
});

test('counts changes against a current version that was stored under an older format', function () {
    $connection = Connection::factory()->create();
    $version = StoredVersions::store($connection, CanonicalEntries::populatedList(), 1);
    $version->update(['hash_format_version' => 0, 'content_hash' => str_repeat('0', 64)]);
    $connection->ensureList()->update(['current_version_id' => $version->id]);

    $plan = app(BackupPlanner::class)->plan($connection, new MediaList([CanonicalEntries::animeEntry(['providerMediaId' => '1'])]));

    expect($plan->decision)->toBe(BackupDecision::Changed)
        ->and($plan->changes->summary())->toBe(['added' => 0, 'removed' => 1, 'updated' => 0]);
});
