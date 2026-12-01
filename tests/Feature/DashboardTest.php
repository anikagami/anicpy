<?php

use App\Backup\SchedulerHeartbeat;
use App\Enums\BackupTrigger;
use App\Enums\MediaType;
use App\Jobs\RunBackup;
use App\Models\BackupRun;
use App\Models\Connection;
use App\Models\ListVersion;
use App\Models\Snapshot;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

/**
 * Create a connection whose current version has the given number of entries.
 *
 * @param  array<string, mixed>  $attributes
 */
function dashboardConnection(int $entries, int $version = 3, array $attributes = []): Connection
{
    $connection = Connection::factory()->create($attributes);
    $current = ListVersion::factory()->for($connection)->create(['version_number' => $version, 'entry_count' => $entries]);
    $connection->ensureList()->update(['current_version_id' => $current->id]);

    return $connection;
}

/**
 * Get the text of the badge on anicpy's card, not of the ones that explain each status.
 */
function anicpyBadge(string $html): string
{
    preg_match('~<[^>]*data-test="scheduler-status"[^>]*>\s*(\w+)\s*<~', $html, $match);

    return $match[1] ?? '';
}

test('guests are redirected to the login page', function () {
    $response = $this->get(route('dashboard'));
    $response->assertRedirect(route('login'));
});

test('authenticated users can visit the dashboard', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $response = $this->get(route('dashboard'));
    $response->assertOk();
});

test('invites the administrator to connect an account when there is none', function () {
    $this->actingAs(User::factory()->create());

    Livewire::test('pages::dashboard')
        ->assertSee('No accounts are connected yet.')
        ->assertSee('No synchronizations have run yet.')
        ->assertSeeHtml('href="'.route('connections.index').'"');
});

test('totals the accounts, snapshots and storage held locally', function () {
    $this->actingAs(User::factory()->create());
    $first = dashboardConnection(40);
    dashboardConnection(2);
    $previous = ListVersion::factory()->for($first)->create(['version_number' => 2, 'entry_count' => 1000]);
    $first->ensureList()->update(['previous_version_id' => $previous->id]);
    Snapshot::factory()->for($first)->count(3)
        ->sequence(fn ($sequence) => ['version_number' => $sequence->index + 1])
        ->create(['size_bytes' => 1024 * 1024]);

    $page = Livewire::test('pages::dashboard');

    expect($page->instance()->totals)->toBe([
        'accounts' => 2,
        'attention' => 0,
        'snapshots' => 3,
        'storage' => '3.0 MB',
    ]);
    $page->assertSeeInOrder(['Accounts', '2', 'Snapshots', '3', 'Storage used', '3.0 MB'])
        ->assertDontSeeHtml('data-test="stat-entries"');
});

test('summarizes each connection with its health, times and latest version', function () {
    $this->actingAs(User::factory()->create());
    $connection = dashboardConnection(12, 4, [
        'username' => 'akira',
        'last_synced_at' => now()->subHours(2),
        'last_changed_at' => now()->subDays(3),
        'next_backup_at' => now()->addHours(5)->addMinutes(30),
    ]);
    BackupRun::factory()->for($connection)->completed()->create();

    Livewire::test('pages::dashboard')
        ->assertSeeHtml('alt="Anica"')
        ->assertSee('akira')
        ->assertDontSee('Anica · akira')
        ->assertSee('Healthy')
        ->assertSee('2 hours ago')
        ->assertSee('3 days ago')
        ->assertSee('5 hours from now')
        ->assertSee('v4 · 12 entries');
});

test('says when a backup is manual only or paused', function () {
    $this->actingAs(User::factory()->create());
    Connection::factory()->create(['username' => 'manual', 'schedule' => 'manual']);
    Connection::factory()->reauthorizationRequired()->create(['username' => 'stopped']);

    Livewire::test('pages::dashboard')
        ->assertSee('Manual only')
        ->assertSee('Paused');
});

test('flags what needs attention with the reason', function () {
    $this->actingAs(User::factory()->create());
    Connection::factory()->reauthorizationRequired()->create(['username' => 'expired']);
    $failing = Connection::factory()->create(['username' => 'failing']);
    BackupRun::factory()->for($failing)->failed('Anica could not be reached.')->create();

    $page = Livewire::test('pages::dashboard')
        ->assertSee('Needs reauthorization')
        ->assertSee('Reconnect the account to resume backups.')
        ->assertSee('Last backup failed')
        ->assertSee('Anica could not be reached.')
        ->assertSee('2 need attention');

    expect($page->instance()->totals['attention'])->toBe(2);
});

test('offers to browse a list only once it has a backup, and to back up only a connected account', function () {
    $this->actingAs(User::factory()->create());
    $backedUp = dashboardConnection(5);
    $fresh = Connection::factory()->create();
    $stopped = Connection::factory()->reauthorizationRequired()->create();

    Livewire::test('pages::dashboard')
        ->assertSeeHtml('href="'.route('anime-list.index', ['connection' => $backedUp->uuid]).'"')
        ->assertDontSeeHtml('href="'.route('anime-list.index', ['connection' => $fresh->uuid]).'"')
        ->assertSeeHtml('data-test="back-up-'.$backedUp->uuid.'"')
        ->assertSeeHtml('data-test="back-up-'.$fresh->uuid.'"')
        ->assertDontSeeHtml('data-test="back-up-'.$stopped->uuid.'"');
});

test('offers to browse each list that has a backup, naming the list once there is more than one', function () {
    $this->actingAs(User::factory()->create());
    $both = dashboardConnection(5, attributes: ['provider' => 'mal', 'username' => 'both']);
    $manga = ListVersion::factory()->for($both)->create(['media_type' => MediaType::Manga, 'entry_count' => 2]);
    $both->ensureList(MediaType::Manga)->update(['current_version_id' => $manga->id]);
    $animeOnly = dashboardConnection(5, attributes: ['provider' => 'mal', 'username' => 'anime-only']);
    $mangaWithoutBackup = Connection::factory()->create(['provider' => 'mal', 'username' => 'empty']);
    $mangaWithoutBackup->ensureList(MediaType::Manga);

    $page = Livewire::test('pages::dashboard')
        ->assertSeeHtml('href="'.route('anime-list.index', ['connection' => $both->uuid]).'"')
        ->assertSeeHtml('href="'.route('manga-list.index', ['connection' => $both->uuid]).'"')
        ->assertSeeHtml('href="'.route('anime-list.index', ['connection' => $animeOnly->uuid]).'"')
        ->assertDontSeeHtml('href="'.route('manga-list.index', ['connection' => $animeOnly->uuid]).'"')
        ->assertDontSeeHtml('href="'.route('manga-list.index', ['connection' => $mangaWithoutBackup->uuid]).'"');

    expect($page->html())->toMatch('~data-test="browse-'.$both->uuid.'-anime"(?:(?!</a>).)*<span>Anime list</span>~s')
        ->and($page->html())->toMatch('~data-test="browse-'.$both->uuid.'-manga"(?:(?!</a>).)*<span>Manga list</span>~s')
        ->and($page->html())->toMatch('~data-test="browse-'.$animeOnly->uuid.'-anime"(?:(?!</a>).)*<span>Browse list</span>~s');
});

test('leaves out the accounts that were disconnected but keeps the ones that need to be reauthorized and every account\'s activity', function () {
    $this->actingAs(User::factory()->create());
    $active = dashboardConnection(10, attributes: ['username' => 'active']);
    $expired = dashboardConnection(5, attributes: ['username' => 'expired', 'status' => 'reauthorization_required']);
    $stopped = dashboardConnection(100, attributes: ['username' => 'stopped', 'status' => 'disconnected']);
    BackupRun::factory()->for($active)->completed()->create(['started_at' => now()->subMinutes(5)]);
    BackupRun::factory()->for($stopped)->completed()->create(['started_at' => now()->subMinutes(10)]);
    Snapshot::factory()->for($stopped)->create(['size_bytes' => 1024 * 1024]);

    $page = Livewire::test('pages::dashboard')
        ->assertSee('active')
        ->assertSee('expired')
        ->assertDontSeeHtml('data-test="browse-'.$stopped->uuid.'-anime"')
        ->assertDontSeeHtml('data-test="back-up-'.$stopped->uuid.'"');

    expect($page->instance()->connections->pluck('id')->all())->toEqualCanonicalizing([$active->id, $expired->id])
        ->and($page->instance()->recentRuns->pluck('connection_id')->all())->toBe([$active->id, $stopped->id])
        ->and($page->instance()->totals)->toMatchArray(['accounts' => 2, 'snapshots' => 1, 'storage' => '1.0 MB']);
});

test('shows whether anicpy is healthy on a card that opens the explanation', function (?string $beatAt, string $badge) {
    $this->actingAs(User::factory()->create());
    $heartbeat = app(SchedulerHeartbeat::class);

    foreach (['2026-11-27 03:00:00', '2026-11-27 03:01:00', '2026-11-27 03:02:00', '2026-11-27 03:03:00', '2026-11-27 03:04:00', '2026-11-27 03:05:00'] as $minute) {
        $this->travelTo($minute);
        $heartbeat->observe();
    }

    if ($beatAt !== null) {
        $this->travelTo($beatAt);
        $heartbeat->beat();
    }

    $this->travelTo('2026-11-27 03:05:00');

    $page = Livewire::test('pages::dashboard')
        ->assertSeeHtmlInOrder(['data-test="stat-scheduler"', 'anicpy', 'data-test="stat-info"', 'data-test="scheduler-status"'])
        ->assertSeeHtml('role="button"')
        ->assertSeeHtml("'anicpy-status'");

    expect(anicpyBadge($page->html()))->toBe($badge);
})->with([
    'before the first report' => [null, 'Unhealthy'],
    'a minute ago' => ['2026-11-27 03:04:00', 'Healthy'],
    'ten minutes ago' => ['2026-11-27 02:55:00', 'Unhealthy'],
]);

test('does not call anicpy unhealthy right after the container was off for a day', function () {
    $this->actingAs(User::factory()->create());
    $heartbeat = app(SchedulerHeartbeat::class);
    $this->travelTo('2026-11-26 12:00:00');
    $heartbeat->beat();
    $heartbeat->observe();

    $this->travelTo('2026-11-27 12:30:00');

    $page = Livewire::test('pages::dashboard');

    expect(anicpyBadge($page->html()))->toBe('Waiting');
});

test('explains each status of anicpy, and what to do when it is unhealthy', function () {
    $this->actingAs(User::factory()->create());

    Livewire::test('pages::dashboard')
        ->assertSeeHtmlInOrder(['anicpy-status-waiting', 'anicpy-status-healthy', 'anicpy-status-unhealthy'])
        ->assertSee('anicpy has not reported in yet.')
        ->assertSee('anicpy reported in within the last 3 minutes, so scheduled backups are being queued.')
        ->assertSee('The status updates every minute, so wait at least a couple of minutes first. If it does not change, try restarting the container.')
        ->assertSeeHtml('data-test="anicpy-status-current"');
});

test('lists the most recent activity first and no more than eight attempts', function () {
    $this->actingAs(User::factory()->create());
    $connection = Connection::factory()->create();

    foreach (range(1, 10) as $minutesAgo) {
        BackupRun::factory()->for($connection)->completed()->create([
            'started_at' => now()->subMinutes($minutesAgo)->subSeconds(30),
            'added_count' => $minutesAgo,
        ]);
    }

    $runs = Livewire::test('pages::dashboard')->instance()->recentRuns;

    expect($runs)->toHaveCount(8)
        ->and($runs->pluck('added_count')->all())->toBe([1, 2, 3, 4, 5, 6, 7, 8]);
});

test('backing up queues a manual backup of that connection only', function () {
    Queue::fake();
    $this->actingAs(User::factory()->create());
    $target = Connection::factory()->create(['username' => 'akira']);
    Connection::factory()->create();

    Livewire::test('pages::dashboard')
        ->call('backUp', $target->uuid)
        ->assertDispatched('toast-show');

    Queue::assertPushed(RunBackup::class, 1);
    Queue::assertPushed(RunBackup::class, fn (RunBackup $job): bool => $job->account->is($target) && $job->trigger === BackupTrigger::Manual && $job->limited);
});

test('backing up is refused within 24 hours of the account\'s last successful backup and allowed after', function () {
    $this->travelTo('2026-11-27 12:00:00');
    Queue::fake();
    $this->actingAs(User::factory()->create());
    $target = Connection::factory()->create(['username' => 'akira', 'last_synced_at' => '2026-11-26 12:00:01']);

    $page = Livewire::test('pages::dashboard')
        ->call('backUp', $target->uuid)
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => str_contains(json_encode($params), 'limited to one every 24 hours')
            && str_contains(json_encode($params), 'Nov 27, 2026 12:00 UTC'));

    Queue::assertNothingPushed();

    $this->travelTo('2026-11-27 12:00:01');
    $page->call('backUp', $target->uuid);

    Queue::assertPushed(RunBackup::class, 1);
});

test('backing up is refused for 5 minutes after a failed backup and allowed after', function () {
    $this->travelTo('2026-11-27 12:00:00');
    Queue::fake();
    $this->actingAs(User::factory()->create());
    $target = Connection::factory()->create(['last_synced_at' => null]);
    BackupRun::factory()->for($target)->failed()->create(['started_at' => '2026-11-27 11:58:00', 'finished_at' => '2026-11-27 11:58:00']);

    $page = Livewire::test('pages::dashboard')
        ->call('backUp', $target->uuid)
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => str_contains(json_encode($params), 'backup of')
            && str_contains(json_encode($params), 'failed')
            && str_contains(json_encode($params), 'Nov 27, 2026 12:03 UTC'));

    Queue::assertNothingPushed();

    $this->travelTo('2026-11-27 12:03:00');
    $page->call('backUp', $target->uuid);

    Queue::assertPushed(RunBackup::class, 1);
});

test('backing up refuses an account that is not connected and one that does not exist', function () {
    Queue::fake();
    $this->actingAs(User::factory()->create());
    $stopped = Connection::factory()->disconnected()->create();
    $expired = Connection::factory()->reauthorizationRequired()->create();

    Livewire::test('pages::dashboard')
        ->call('backUp', $stopped->uuid)
        ->assertDispatched('toast-show')
        ->call('backUp', $expired->uuid)
        ->call('backUp', 'no-such-connection')
        ->assertDispatched('toast-show');

    Queue::assertNothingPushed();
});

test('renders from local data without contacting the provider', function () {
    $this->actingAs(User::factory()->create());
    Http::preventStrayRequests();
    dashboardConnection(7, attributes: ['status' => 'reauthorization_required']);

    $this->get(route('dashboard'))->assertOk()->assertSee('7 entries');

    Http::assertNothingSent();
});
