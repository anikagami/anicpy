<?php

use App\Backup\BackupLock;
use App\Backup\BackupSettings;
use App\Enums\BackupSchedule;
use App\Enums\BackupTrigger;
use App\Jobs\RunBackup;
use App\Models\BackupRun;
use App\Models\Connection;
use App\Models\Credential;
use App\Models\Snapshot;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\Support\AnicaFixtures;
use Tests\Support\Archives;
use Tests\Support\CanonicalEntries;

beforeEach(function () {
    $this->actingAs(User::factory()->create());
});

test('keeps adding an account available once the provider already has connected accounts', function () {
    Connection::factory()->create(['username' => 'akira']);

    Livewire::test('pages::connections.index')
        ->assertSeeHtml('alt="Anica"')
        ->assertSee('akira')
        ->assertSeeHtml('data-test="add-account"')
        ->assertSee('Add account');
});

test('labels a renamed connection with its display name and still shows the provider\'s logo and the username', function () {
    Connection::factory()->create(['username' => 'akira', 'display_name' => 'Main account']);

    Livewire::test('pages::connections.index')
        ->assertSee('Main account')
        ->assertSeeHtml('alt="Anica"')
        ->assertSee('akira');
});

test('shows the schedule of each connection and when it backs up next', function () {
    Connection::factory()->create([
        'username' => 'akira',
        'schedule' => BackupSchedule::EveryTwoWeeks,
        'schedule_time' => '08:30',
        'schedule_timezone' => 'Asia/Jakarta',
        'next_backup_at' => now()->addHours(2)->addMinutes(30),
    ]);
    Connection::factory()->create(['username' => 'manual', 'schedule' => BackupSchedule::Manual]);

    Livewire::test('pages::connections.index')
        ->assertSee('Every two weeks · 08:30 Asia/Jakarta')
        ->assertSee('2 hours from now')
        ->assertSee('Manual only');
});

test('backing up queues a manual backup of the chosen connection only', function () {
    Queue::fake();
    $target = Connection::factory()->create();
    Connection::factory()->create();

    Livewire::test('pages::connections.index')
        ->assertSeeHtml('data-test="back-up-'.$target->uuid.'"')
        ->call('backUp', $target->uuid);

    Queue::assertPushed(RunBackup::class, 1);
    Queue::assertPushed(RunBackup::class, fn (RunBackup $job): bool => $job->account->is($target) && $job->trigger === BackupTrigger::Manual);
});

test('an account that is not connected offers to reconnect instead of backing up', function () {
    $expired = Connection::factory()->reauthorizationRequired()->create();

    Livewire::test('pages::connections.index')
        ->assertSeeHtml('data-test="reconnect-'.$expired->uuid.'"')
        ->assertDontSeeHtml('data-test="back-up-'.$expired->uuid.'"');
});

test('tells the administrator to reconnect an account whose authorization was rejected', function () {
    Connection::factory()->reauthorizationRequired()->create(['username' => 'akira']);

    Livewire::test('pages::connections.index')
        ->assertSee('Reauthorization required')
        ->assertSee('Reconnect the account to resume backups.');
});

test('shows why the latest backup of an account failed', function () {
    $connection = Connection::factory()->create();
    BackupRun::factory()->for($connection)->failed('Anica could not be reached.')->create();

    Livewire::test('pages::connections.index')
        ->assertSee('Anica could not be reached.');
});

/**
 * Get the markup of the connections table.
 */
function connectionsTable(string $html): string
{
    preg_match('~<table[^>]*data-test="connections".*?</table>~s', $html, $match);

    return $match[0] ?? '';
}

test('leaves the connections table exactly as it was while a pairing waits for approval in the modal', function (string $start) {
    $this->freezeSecond();
    Http::preventStrayRequests();
    Http::fake(['*/oauth2/device/code' => Http::response(AnicaFixtures::deviceCode())]);
    $connected = Connection::factory()->create(['username' => 'akira']);
    $flagged = Connection::factory()->reauthorizationRequired()->create(['username' => 'mika']);
    $page = Livewire::test('pages::connections.index');
    $before = connectionsTable($page->html());

    $page->call($start, $start === 'startPairing' ? 'anica' : $flagged->uuid)
        ->assertSee('Waiting for your approval. This page checks automatically.')
        ->assertSeeHtml('data-test="back-up-'.$connected->uuid.'"')
        ->assertSeeHtml('data-test="edit-'.$connected->uuid.'"')
        ->assertSeeHtml('data-test="reconnect-'.$flagged->uuid.'"');

    expect($before)->not->toBe('')
        ->and(connectionsTable($page->html()))->toBe($before);
})->with([
    'adding an account' => ['startPairing'],
    'reconnecting one' => ['startReconnect'],
]);

test('opening the settings loads the chosen connection', function () {
    $other = Connection::factory()->create(['display_name' => 'Someone else']);
    $target = Connection::factory()->create([
        'display_name' => 'Main account',
        'schedule' => BackupSchedule::Weekly,
        'schedule_time' => '21:15',
        'schedule_timezone' => 'Europe/Paris',
    ]);

    Livewire::test('pages::connections.index')
        ->call('edit', $target->uuid)
        ->assertSet('editingConnection', $target->uuid)
        ->assertSet('displayName', 'Main account')
        ->assertSet('schedule', 'weekly')
        ->assertSet('scheduleTime', '21:15')
        ->assertSet('scheduleTimezone', 'Europe/Paris')
        ->assertDispatched('modal-show');

    expect($other->refresh()->display_name)->toBe('Someone else');
});

test('offers the timezones labelled with their offset from GMT, earliest first', function () {
    $target = Connection::factory()->create();

    Livewire::test('pages::connections.index')
        ->call('edit', $target->uuid)
        ->assertSeeHtmlInOrder([
            'Application default',
            '(GMT -11:00) Pacific/Midway',
            '(GMT -03:30) America/St_Johns',
            '(GMT +00:00) UTC',
            '(GMT +07:00) Asia/Jakarta',
            '(GMT +14:00) Pacific/Kiritimati',
        ])
        ->set('scheduleTimezone', 'Asia/Jakarta')
        ->call('saveSettings')
        ->assertHasNoErrors();

    expect($target->refresh()->schedule_timezone)->toBe('Asia/Jakarta');
});

test('saving changes the name and schedule of the chosen connection only', function () {
    $this->travelTo('2026-11-27 04:00:00');
    $target = Connection::factory()->create(['schedule' => BackupSchedule::Weekly, 'schedule_time' => '03:00']);
    $other = Connection::factory()->create(['display_name' => 'Untouched', 'next_backup_at' => '2026-11-28 03:00:00']);

    Livewire::test('pages::connections.index')
        ->call('edit', $target->uuid)
        ->set('displayName', '  Main account ')
        ->set('schedule', 'every_2_weeks')
        ->set('scheduleTime', '08:30')
        ->set('scheduleTimezone', 'Asia/Jakarta')
        ->call('saveSettings')
        ->assertHasNoErrors()
        ->assertDispatched('modal-close');

    expect($target->refresh())
        ->display_name->toBe('Main account')
        ->schedule->toBe(BackupSchedule::EveryTwoWeeks)
        ->schedule_time->toBe('08:30')
        ->schedule_timezone->toBe('Asia/Jakarta')
        ->and($target->next_backup_at->toDateTimeString())->toBe('2026-12-11 01:30:00')
        ->and($other->refresh()->display_name)->toBe('Untouched')
        ->and($other->next_backup_at->toDateTimeString())->toBe('2026-11-28 03:00:00');
});

test('refuses a backup time closer than 10 minutes to another account of the same provider', function (string $otherTime, string $otherTimezone, string $chosen) {
    Connection::factory()->create(['username' => 'bao', 'schedule_time' => $otherTime, 'schedule_timezone' => $otherTimezone]);
    $target = Connection::factory()->create(['schedule_time' => '12:00', 'schedule_timezone' => 'UTC', 'next_backup_at' => '2026-12-04 12:00:00']);

    Livewire::test('pages::connections.index')
        ->call('edit', $target->uuid)
        ->set('scheduleTime', $chosen)
        ->call('saveSettings')
        ->assertHasErrors('scheduleTime')
        ->assertSee('Another Anica account, bao, is backed up at')
        ->assertSee('Choose a time at least 10 minutes away from it.')
        ->assertNotDispatched('modal-close');

    expect($target->refresh())
        ->schedule_time->toBe('12:00')
        ->next_backup_at->toDateTimeString()->toBe('2026-12-04 12:00:00');
})->with([
    '5 minutes after' => ['03:00', 'UTC', '03:05'],
    '9 minutes before' => ['03:00', 'UTC', '02:51'],
    'at the same time' => ['03:00', 'UTC', '03:00'],
    'across midnight' => ['00:03', 'UTC', '23:55'],
    'in another timezone, compared on one clock' => ['10:00', 'Asia/Jakarta', '03:09'],
]);

test('allows a backup time at least 10 minutes from the other accounts that count', function (array $other, string $chosen) {
    Connection::factory()->create($other);
    $target = Connection::factory()->create(['schedule_time' => '12:00', 'schedule_timezone' => 'UTC']);

    Livewire::test('pages::connections.index')
        ->call('edit', $target->uuid)
        ->set('scheduleTime', $chosen)
        ->call('saveSettings')
        ->assertHasNoErrors()
        ->assertDispatched('modal-close');

    expect($target->refresh()->schedule_time)->toBe($chosen);
})->with([
    'exactly 10 minutes away' => [['schedule_time' => '03:00'], '03:10'],
    'an account of another provider at the same time' => [['provider' => 'mock', 'schedule_time' => '03:00'], '03:00'],
    'an account that is only backed up by hand at the same time' => [['schedule' => BackupSchedule::Manual, 'schedule_time' => '03:00'], '03:00'],
]);

test('does not refuse a rename over a time the account already had', function () {
    Connection::factory()->create(['schedule_time' => '03:00']);
    $target = Connection::factory()->create(['schedule_time' => '03:00']);

    Livewire::test('pages::connections.index')
        ->call('edit', $target->uuid)
        ->set('displayName', 'Renamed')
        ->call('saveSettings')
        ->assertHasNoErrors()
        ->assertDispatched('modal-close');

    expect($target->refresh()->display_name)->toBe('Renamed');
});

test('checks the time when an account goes from manual to a schedule, but not when it goes to manual', function () {
    Connection::factory()->create(['schedule_time' => '03:00']);
    $manual = Connection::factory()->create(['schedule' => BackupSchedule::Manual, 'schedule_time' => '03:00']);
    $weekly = Connection::factory()->create(['schedule_time' => '12:00']);

    Livewire::test('pages::connections.index')
        ->call('edit', $manual->uuid)
        ->set('schedule', 'weekly')
        ->call('saveSettings')
        ->assertHasErrors('scheduleTime');

    Livewire::test('pages::connections.index')
        ->call('edit', $weekly->uuid)
        ->set('schedule', 'manual')
        ->set('scheduleTime', '03:00')
        ->call('saveSettings')
        ->assertHasNoErrors();

    expect($manual->refresh()->schedule)->toBe(BackupSchedule::Manual)
        ->and($weekly->refresh()->schedule)->toBe(BackupSchedule::Manual);
});

test('a manual schedule leaves the account without a due backup', function () {
    $connection = Connection::factory()->create(['next_backup_at' => now()->addDay()]);

    Livewire::test('pages::connections.index')
        ->call('edit', $connection->uuid)
        ->set('schedule', 'manual')
        ->call('saveSettings')
        ->assertHasNoErrors();

    expect($connection->refresh())->schedule->toBe(BackupSchedule::Manual)->next_backup_at->toBeNull();
});

test('renaming alone does not move the next backup', function () {
    $due = now()->addDays(3)->startOfMinute();
    $connection = Connection::factory()->create(['schedule' => BackupSchedule::Weekly, 'next_backup_at' => $due]);

    Livewire::test('pages::connections.index')
        ->call('edit', $connection->uuid)
        ->set('displayName', 'Renamed')
        ->call('saveSettings')
        ->assertHasNoErrors();

    expect($connection->refresh())->display_name->toBe('Renamed')
        ->and($connection->next_backup_at->equalTo($due))->toBeTrue();
});

test('clearing the name goes back to the username', function () {
    $connection = Connection::factory()->create(['display_name' => 'Main account']);

    Livewire::test('pages::connections.index')
        ->call('edit', $connection->uuid)
        ->set('displayName', '')
        ->call('saveSettings');

    expect($connection->refresh()->display_name)->toBeNull();
});

test('refuses settings that are not valid and changes nothing', function (string $field, string $value) {
    $connection = Connection::factory()->create(['display_name' => 'Keep']);

    Livewire::test('pages::connections.index')
        ->call('edit', $connection->uuid)
        ->set($field, $value)
        ->call('saveSettings')
        ->assertHasErrors($field)
        ->assertNotDispatched('modal-close');

    expect($connection->refresh())
        ->display_name->toBe('Keep')
        ->schedule->toBe(BackupSchedule::Weekly)
        ->schedule_time->toBe('03:00')
        ->schedule_timezone->toBeNull();
})->with([
    'unknown schedule' => ['schedule', 'hourly'],
    'a schedule more frequent than weekly' => ['schedule', 'daily'],
    'every few hours' => ['schedule', 'every_6_hours'],
    'time that is not a time' => ['scheduleTime', '25:99'],
    'unknown timezone' => ['scheduleTimezone', 'Mars/Olympus'],
    'name that is too long' => ['displayName', str_repeat('a', 101)],
]);

test('saving cannot be pointed at another connection from the browser', function () {
    $target = Connection::factory()->create();
    $other = Connection::factory()->create();

    $page = Livewire::test('pages::connections.index')->call('edit', $target->uuid);

    expect(fn () => $page->set('editingConnection', $other->uuid))->toThrow(CannotUpdateLockedPropertyException::class);
});

test('saving settings of a connection that no longer exists reports it', function () {
    $connection = Connection::factory()->create();

    $page = Livewire::test('pages::connections.index')->call('edit', $connection->uuid);
    $connection->delete();

    $page->call('saveSettings')->assertSee('That connection no longer exists.');
});

test('editing a connection that does not exist reports it', function () {
    Livewire::test('pages::connections.index')
        ->call('edit', 'no-such-connection')
        ->assertSet('editingConnection', null)
        ->assertSee('That connection no longer exists.');
});

test('a disconnected account keeps no due time when its schedule changes', function () {
    $connection = Connection::factory()->disconnected()->create(['next_backup_at' => null]);

    Livewire::test('pages::connections.index')
        ->call('edit', $connection->uuid)
        ->set('schedule', 'monthly')
        ->call('saveSettings')
        ->assertHasNoErrors();

    expect($connection->refresh())->schedule->toBe(BackupSchedule::Monthly)->next_backup_at->toBeNull();
});

test('opening the settings loads the retention of the chosen connection', function () {
    $target = Connection::factory()->create(['retention_keep_last' => 10, 'retention_max_age_days' => 90]);
    $other = Connection::factory()->create();

    Livewire::test('pages::connections.index')
        ->call('edit', $target->uuid)
        ->assertSet('keepLast', '10')
        ->assertSet('maxAgeDays', '90')
        ->call('edit', $other->uuid)
        ->assertSet('keepLast', '')
        ->assertSet('maxAgeDays', '');
});

test('saving sets the retention of the chosen connection only', function () {
    $target = Connection::factory()->create();
    $other = Connection::factory()->create(['retention_keep_last' => 4]);

    Livewire::test('pages::connections.index')
        ->call('edit', $target->uuid)
        ->set('keepLast', '10')
        ->set('maxAgeDays', '90')
        ->call('saveSettings')
        ->assertHasNoErrors();

    expect($target->refresh())->retention_keep_last->toBe(10)->retention_max_age_days->toBe(90)
        ->and($other->refresh()->retention_keep_last)->toBe(4);
});

test('emptying the retention goes back to keeping every snapshot', function () {
    $connection = Connection::factory()->create(['retention_keep_last' => 10, 'retention_max_age_days' => 90]);

    Livewire::test('pages::connections.index')
        ->call('edit', $connection->uuid)
        ->set('keepLast', '')
        ->set('maxAgeDays', '')
        ->call('saveSettings')
        ->assertHasNoErrors();

    expect($connection->refresh())->retention_keep_last->toBeNull()->retention_max_age_days->toBeNull();
});

test('refuses a retention that is not valid', function (string $field, string $value) {
    $connection = Connection::factory()->create();

    Livewire::test('pages::connections.index')
        ->call('edit', $connection->uuid)
        ->set($field, $value)
        ->call('saveSettings')
        ->assertHasErrors($field);

    expect($connection->refresh())->retention_keep_last->toBeNull()->retention_max_age_days->toBeNull();
})->with([
    'none to keep' => ['keepLast', '0'],
    'not a number' => ['keepLast', 'many'],
    'not whole' => ['maxAgeDays', '1.5'],
    'negative age' => ['maxAgeDays', '-1'],
]);

test('says how long each connection keeps its snapshots', function () {
    Connection::factory()->create(['username' => 'everything']);
    Connection::factory()->create(['username' => 'counted', 'retention_keep_last' => 10]);
    Connection::factory()->create(['username' => 'both', 'retention_keep_last' => 5, 'retention_max_age_days' => 30]);

    Livewire::test('pages::connections.index')
        ->assertSee('Keeps every snapshot')
        ->assertSee('Keeps the latest 10')
        ->assertSee('Keeps the latest 5 · Deletes after 30 days');
});

test('offers to disconnect and remove a connected account, and only to remove a disconnected one', function () {
    $connected = Connection::factory()->create(['username' => 'akira']);

    Livewire::test('pages::connections.index')
        ->assertSeeHtml('data-test="remove-'.$connected->uuid.'"')
        ->assertSee('Disconnect & Remove');

    $connected->delete();
    $disconnected = Connection::factory()->disconnected()->create(['username' => 'stopped']);

    Livewire::test('pages::connections.index')
        ->assertSeeHtml('data-test="remove-'.$disconnected->uuid.'"')
        ->assertDontSee('Disconnect & Remove')
        ->assertSee('Remove');
});

test('asking to remove an account warns what is deleted and points to the snapshots to copy first, deleting nothing yet', function () {
    Storage::fake('backups');
    $connection = Connection::factory()->create(['username' => 'akira']);
    Credential::factory()->for($connection)->create();
    Archives::store($connection, CanonicalEntries::populatedList(), '2026-11-01 03:00:00');
    Archives::store($connection, CanonicalEntries::animeListOf([['providerMediaId' => '1', 'title' => 'Show 1']]), '2026-11-02 03:00:00');

    Livewire::test('pages::connections.index')
        ->call('confirmRemove', $connection->uuid)
        ->assertSet('removingConnection', $connection->uuid)
        ->assertDispatched('modal-show')
        ->assertSee('Disconnect and remove this account?')
        ->assertSee('All the data related to this account will be deleted.')
        ->assertSee('Its 2 snapshots')
        ->assertDontSee('saved lists')
        ->assertDontSee('backup history')
        ->assertSee('If you plan to keep these backups, copy the snapshot files first.')
        ->assertSeeHtml('href="'.route('snapshots.index', ['connection' => $connection->uuid]).'"')
        ->assertSeeHtml('data-test="confirm-remove"');

    expect(Connection::query()->whereKey($connection->id)->exists())->toBeTrue()
        ->and(Snapshot::query()->count())->toBe(2)
        ->and($connection->fresh()->credential)->not->toBeNull();
});

test('the removal modal of a disconnected account without snapshots only asks to remove it', function () {
    $connection = Connection::factory()->disconnected()->create();

    Livewire::test('pages::connections.index')
        ->call('confirmRemove', $connection->uuid)
        ->assertSee('Remove this account?')
        ->assertSee('This cannot be undone.')
        ->assertDontSee('will be deleted for good')
        ->assertDontSee('copy the snapshot files first')
        ->assertDontSee('Disconnect and remove this account?')
        ->assertDontSee('the authorization on the provider');
});

test('confirming the removal deletes the account with its snapshots and files, and keeps the other accounts', function (bool $disconnected) {
    Storage::fake('backups');
    $connection = Connection::factory()->state($disconnected ? ['status' => 'disconnected'] : [])->create(['provider' => 'anica', 'username' => 'akira']);
    $other = Connection::factory()->create(['username' => 'bao']);
    $snapshot = Archives::store($connection, CanonicalEntries::populatedList(), '2026-11-01 03:00:00');
    Archives::store($other, CanonicalEntries::populatedList(), '2026-11-01 03:00:00');
    Credential::factory()->for($connection)->create();

    Livewire::test('pages::connections.index')
        ->call('confirmRemove', $connection->uuid)
        ->call('removeAccount')
        ->assertDispatched('modal-close')
        ->assertSee('Removed the Anica account akira and everything stored for it.')
        ->assertDontSeeHtml('data-test="remove-'.$connection->uuid.'"')
        ->assertSeeHtml('data-test="remove-'.$other->uuid.'"');

    expect(Connection::query()->whereKey($connection->id)->exists())->toBeFalse()
        ->and(Credential::query()->count())->toBe(0)
        ->and(Storage::disk('backups')->exists($snapshot->path))->toBeFalse()
        ->and(Snapshot::query()->where('connection_id', $other->id)->count())->toBe(1);
})->with([
    'a connected account' => [false],
    'a disconnected account' => [true],
]);

test('removing is only possible for the account whose confirmation was opened', function () {
    $connection = Connection::factory()->create();

    $page = Livewire::test('pages::connections.index')
        ->call('removeAccount')
        ->assertSee('That connection no longer exists.');

    expect(Connection::query()->whereKey($connection->id)->exists())->toBeTrue()
        ->and(fn () => $page->set('removingConnection', $connection->uuid))->toThrow(CannotUpdateLockedPropertyException::class);
});

test('asking to remove a connection that no longer exists reports it without opening the modal', function () {
    Livewire::test('pages::connections.index')
        ->call('confirmRemove', '00000000-0000-0000-0000-000000000000')
        ->assertSee('That connection no longer exists.')
        ->assertNotDispatched('modal-show');
});

test('removing while a backup of the account is running reports it and deletes nothing', function () {
    Storage::fake('backups');
    $connection = Connection::factory()->create();
    $snapshot = Archives::store($connection, CanonicalEntries::populatedList(), '2026-11-01 03:00:00');
    $lock = app(BackupLock::class)->for($connection);
    $lock->get();

    Livewire::test('pages::connections.index')
        ->call('confirmRemove', $connection->uuid)
        ->call('removeAccount')
        ->assertSee('A backup of this account is running. Try again when it has finished.');

    expect(Connection::query()->whereKey($connection->id)->exists())->toBeTrue()
        ->and(Storage::disk('backups')->exists($snapshot->path))->toBeTrue();

    $lock->release();
});

test('asks to turn on Set & Forget next to Add account while an Anica account is connected and reporting is off', function () {
    Connection::factory()->create(['provider' => 'anica']);

    Livewire::test('pages::connections.index')
        ->assertSeeHtmlInOrder(['data-test="add-account"', 'data-test="turn-on-reporting"'])
        ->assertSee('Turn on Set & Forget!')
        ->assertSeeHtml('href="'.route('backup-settings.edit').'#reporting"');
});

test('does not ask to turn on Set & Forget when reporting is on or no Anica account is connected', function (callable $arrange) {
    $arrange();

    Livewire::test('pages::connections.index')
        ->assertSeeHtml('data-test="add-account"')
        ->assertDontSeeHtml('data-test="turn-on-reporting"');
})->with([
    'reporting is already on' => [function () {
        app(BackupSettings::class)->saveReportsStatusToAnica(true);
        Connection::factory()->create(['provider' => 'anica']);
    }],
    'no account at all' => [fn () => null],
    'only an Anica account that is disconnected' => [fn () => Connection::factory()->disconnected()->create(['provider' => 'anica'])],
    'only an account of another provider' => [fn () => Connection::factory()->create(['provider' => 'anilist'])],
]);
