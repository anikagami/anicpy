<?php

use App\Enums\MediaType;
use App\Models\BackupRun;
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
 * Create an account whose anime list has three versions and whose manga list has two.
 */
function accountWithAnimeAndMangaSnapshots(array $attributes = []): Connection
{
    $connection = Connection::factory()->create(array_merge(['provider' => 'mal', 'username' => 'akira'], $attributes));
    $connection->ensureList(MediaType::Manga);

    foreach ([1, 2, 3] as $number) {
        $entries = array_map(fn (int $id): array => ['providerMediaId' => (string) $id, 'title' => "Show {$id}"], range(1, $number));
        Archives::store($connection, CanonicalEntries::animeListOf($entries), "2026-11-2{$number} 03:00:00");
    }

    foreach ([1, 2] as $number) {
        $entries = array_map(fn (int $id): array => ['providerMediaId' => (string) $id, 'title' => "Comic {$id}"], range(1, $number));
        Archives::store($connection, CanonicalEntries::animeListOf($entries), "2026-11-2{$number} 04:00:00", MediaType::Manga);
    }

    return $connection;
}

test('shows no choice of list for an account that backs up one', function () {
    $connection = Connection::factory()->create();
    Archives::store($connection, CanonicalEntries::populatedList());

    Livewire::test('pages::snapshots.index')
        ->assertDontSeeHtml('data-test="list-switcher"')
        ->assertSeeHtml('data-test="snapshot-1"');
});

test('lists the anime snapshots first and the manga snapshots when the manga list is chosen', function () {
    $connection = accountWithAnimeAndMangaSnapshots();

    $page = Livewire::test('pages::snapshots.index', ['connection' => $connection->uuid])
        ->assertSeeHtml('data-test="list-switcher"')
        ->assertSet('mediaType', 'anime')
        ->assertSeeHtml('data-test="snapshot-3"');

    expect($page->instance()->snapshots->total())->toBe(3);

    $page->set('mediaType', 'manga')
        ->assertSeeHtml('data-test="snapshot-2"')
        ->assertDontSeeHtml('data-test="snapshot-3"');

    expect($page->instance()->snapshots->total())->toBe(2)
        ->and($page->instance()->snapshots->pluck('media_type')->unique()->all())->toBe([MediaType::Manga]);
});

test('opens on the list named in the address and falls back to the first for one it does not know', function (string $requested, string $shown) {
    $connection = accountWithAnimeAndMangaSnapshots();

    $page = Livewire::test('pages::snapshots.index', ['connection' => $connection->uuid, 'mediaType' => $requested])
        ->assertSet('mediaType', $shown);

    expect($page->instance()->selectedType->value)->toBe($shown);
})->with([
    'manga' => ['manga', 'manga'],
    'anime' => ['anime', 'anime'],
    'an unknown list' => ['comics', 'anime'],
]);

test('says where each list stands on its card', function () {
    $connection = accountWithAnimeAndMangaSnapshots();

    Livewire::test('pages::snapshots.index', ['connection' => $connection->uuid])
        ->assertSeeInOrder(['Anime', 'v3 · 3 entries', 'Manga', 'v2 · 2 entries']);
});

test('shows a list that is switched off while it still has a history, and hides one that never had any', function () {
    $connection = accountWithAnimeAndMangaSnapshots();
    $connection->ensureList(MediaType::Manga)->update(['enabled' => false]);

    Livewire::test('pages::snapshots.index', ['connection' => $connection->uuid])
        ->assertSeeHtml('data-test="list-off-manga"');

    $anime = Connection::factory()->create(['provider' => 'mal', 'username' => 'zzz']);
    $anime->ensureList(MediaType::Manga)->update(['enabled' => false]);

    Livewire::test('pages::snapshots.index', ['connection' => $anime->uuid])
        ->assertDontSeeHtml('data-test="list-switcher"');
});

test('marks the working versions of the chosen list, not of the other', function () {
    $connection = accountWithAnimeAndMangaSnapshots();

    $page = Livewire::test('pages::snapshots.index', ['connection' => $connection->uuid, 'mediaType' => 'manga']);

    expect($page->instance()->workingVersion(Snapshot::query()->where('media_type', MediaType::Manga)->where('version_number', 2)->sole()))->toBe('Current')
        ->and($page->instance()->workingVersion(Snapshot::query()->where('media_type', MediaType::Manga)->where('version_number', 1)->sole()))->toBe('Previous');
});

test('counts the snapshots a retention would delete for the chosen list only', function () {
    $connection = accountWithAnimeAndMangaSnapshots();
    $connection->update(['retention_keep_last' => 1]);

    $page = Livewire::test('pages::snapshots.index', ['connection' => $connection->uuid]);

    expect($page->instance()->expiredCount)->toBe(1);

    $page->set('mediaType', 'manga');

    expect($page->instance()->expiredCount)->toBe(0);
});

test('compares the latest two versions of the chosen list', function () {
    $connection = accountWithAnimeAndMangaSnapshots();

    Livewire::test('pages::snapshots.compare', ['connection' => $connection->uuid])
        ->assertSeeHtml('data-test="list-switcher"')
        ->assertSee('Version 2 to version 3')
        ->assertSee('Show 3')
        ->set('mediaType', 'manga')
        ->assertSee('Version 1 to version 2')
        ->assertSee('Comic 2')
        ->assertDontSee('Show 3');
});

test('offers only the snapshots of the chosen list to compare', function () {
    $connection = accountWithAnimeAndMangaSnapshots();

    $page = Livewire::test('pages::snapshots.compare', ['connection' => $connection->uuid, 'mediaType' => 'manga']);

    expect($page->instance()->snapshots->pluck('media_type')->unique()->all())->toBe([MediaType::Manga])
        ->and($page->instance()->snapshots)->toHaveCount(2);
});

test('names the kind of list in the file that is downloaded, except for anime', function () {
    $connection = accountWithAnimeAndMangaSnapshots();

    $manga = Snapshot::query()->where('media_type', MediaType::Manga)->where('version_number', 1)->sole();
    $anime = Snapshot::query()->where('media_type', MediaType::Anime)->where('version_number', 1)->sole();

    expect($this->get(route('snapshots.download', $manga))->assertOk()->headers->get('Content-Disposition'))->toContain('mal-akira-manga-')
        ->and($this->get(route('snapshots.download', $anime))->assertOk()->headers->get('Content-Disposition'))->toContain('mal-akira-2026')
        ->not->toContain('manga');
});

test('shows the latest version of every list on the dashboard, and says which list a run was of', function () {
    $connection = accountWithAnimeAndMangaSnapshots();
    BackupRun::factory()->for($connection)->completed()->create(['media_type' => MediaType::Manga]);

    Livewire::test('pages::dashboard')
        ->assertSeeHtml('data-test="latest-version-anime"')
        ->assertSeeHtml('data-test="latest-version-manga"')
        ->assertSeeInOrder(['Anime', 'v3 · 3 entries', 'Manga', 'v2 · 2 entries'])
        ->assertSeeHtml('data-test="recent-activity"')
        ->assertSeeHtml('<span data-test="run-list">Manga</span>');
});

test('says which list a synchronization was of and links to the snapshot in that list', function () {
    $connection = accountWithAnimeAndMangaSnapshots();
    $snapshot = Snapshot::query()->where('media_type', MediaType::Manga)->where('version_number', 2)->sole();
    BackupRun::factory()->for($connection)->completed()->create(['media_type' => MediaType::Manga, 'snapshot_id' => $snapshot->id]);

    Livewire::test('pages::sync-history.index')
        ->assertSeeHtml('data-test="run-list"')
        ->assertSeeHtml('href="'.e(route('snapshots.index', ['connection' => $connection->uuid, 'list' => 'manga', 'version' => 2])).'"');
});
