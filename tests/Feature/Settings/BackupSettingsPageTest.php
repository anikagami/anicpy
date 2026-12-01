<?php

use App\Backup\BackupSettings;
use App\Enums\BackupSchedule;
use App\Models\Connection;
use App\Models\Credential;
use App\Models\User;
use Illuminate\Support\Facades\Date;
use Livewire\Livewire;

beforeEach(function () {
    $this->actingAs(User::factory()->create());
});

test('guests cannot open the backup settings', function () {
    auth()->logout();

    $this->get(route('backup-settings.edit'))->assertRedirect(route('login'));
});

test('the settings navigation links to the backup settings', function () {
    $this->get(route('profile.edit'))
        ->assertOk()
        ->assertSee('href="'.route('backup-settings.edit').'"', false);
});

test('starts from the defaults, which keep the latest 3 snapshots', function () {
    Livewire::test('pages::settings.backups')
        ->assertSet('timezone', 'UTC')
        ->assertSet('schedule', 'weekly')
        ->assertSet('keepLast', '3')
        ->assertSet('maxAgeDays', '')
        ->assertSee('Leave empty to keep every snapshot indefinitely.')
        ->assertSee('Every new account is given its own random backup time')
        ->assertDontSeeHtml('wire:model="scheduleTime"');
});

test('shows the settings that are stored', function () {
    app(BackupSettings::class)->save('Asia/Jakarta', BackupSchedule::Weekly, 12, 365);

    Livewire::test('pages::settings.backups')
        ->assertSet('timezone', 'Asia/Jakarta')
        ->assertSet('schedule', 'weekly')
        ->assertSet('keepLast', '12')
        ->assertSet('maxAgeDays', '365');
});

test('saves the timezone, the default schedule and the default retention', function () {
    Livewire::test('pages::settings.backups')
        ->set('timezone', 'Europe/Paris')
        ->set('schedule', 'every_2_weeks')
        ->set('keepLast', '20')
        ->set('maxAgeDays', '180')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('toast-show');

    $settings = new BackupSettings;

    expect($settings->timezone())->toBe('Europe/Paris')
        ->and($settings->defaultSchedule())->toBe(BackupSchedule::EveryTwoWeeks)
        ->and($settings->defaultKeepLast())->toBe(20)
        ->and($settings->defaultMaxAgeDays())->toBe(180);
});

test('empty retention means keeping every snapshot', function () {
    app(BackupSettings::class)->save('UTC', BackupSchedule::Weekly, 5, 30);

    Livewire::test('pages::settings.backups')
        ->set('keepLast', '')
        ->set('maxAgeDays', '')
        ->call('save')
        ->assertHasNoErrors();

    expect((new BackupSettings)->defaultKeepLast())->toBeNull()
        ->and((new BackupSettings)->defaultMaxAgeDays())->toBeNull();
});

test('refuses settings that are not valid and stores nothing', function (string $field, string $value) {
    Livewire::test('pages::settings.backups')
        ->set($field, $value)
        ->call('save')
        ->assertHasErrors($field)
        ->assertNotDispatched('toast-show');

    expect((new BackupSettings)->timezone())->toBe('UTC')
        ->and((new BackupSettings)->defaultKeepLast())->toBe(3);
})->with([
    'unknown timezone' => ['timezone', 'Mars/Olympus'],
    'no timezone' => ['timezone', ''],
    'unknown schedule' => ['schedule', 'hourly'],
    'a schedule more frequent than weekly' => ['schedule', 'daily'],
    'every few hours' => ['schedule', 'every_12_hours'],
    'retention of zero' => ['keepLast', '0'],
    'retention that is not a number' => ['keepLast', 'many'],
    'retention that is not whole' => ['keepLast', '2.5'],
    'age of zero' => ['maxAgeDays', '0'],
    'age that is too large' => ['maxAgeDays', '99999'],
]);

test('a new timezone moves the next backup of the accounts that follow it, and of no others', function () {
    $this->travelTo('2026-11-27 04:00:00');
    $due = Date::parse('2026-11-28 03:00:00');
    $following = Connection::factory()->create(['next_backup_at' => $due]);
    $ownTimezone = Connection::factory()->create(['schedule_timezone' => 'Europe/Paris', 'next_backup_at' => $due]);
    $manual = Connection::factory()->create(['schedule' => BackupSchedule::Manual, 'next_backup_at' => null]);
    $stopped = Connection::factory()->disconnected()->create(['next_backup_at' => null]);

    Livewire::test('pages::settings.backups')
        ->set('timezone', 'Asia/Jakarta')
        ->call('save');

    expect($following->refresh()->next_backup_at->toDateTimeString())->toBe('2026-12-03 20:00:00')
        ->and($ownTimezone->refresh()->next_backup_at->equalTo($due))->toBeTrue()
        ->and($manual->refresh()->next_backup_at)->toBeNull()
        ->and($stopped->refresh()->next_backup_at)->toBeNull();
});

test('saving without a new timezone leaves every next backup where it is', function () {
    $due = now()->addDays(3)->startOfMinute();
    $connection = Connection::factory()->create(['schedule' => BackupSchedule::Weekly, 'next_backup_at' => $due]);

    Livewire::test('pages::settings.backups')
        ->set('keepLast', '5')
        ->call('save');

    expect($connection->refresh()->next_backup_at->equalTo($due))->toBeTrue();
});

test('shows times in the administrator\'s timezone', function () {
    app(BackupSettings::class)->save('Asia/Jakarta', BackupSchedule::Weekly, null, null);

    $this->blade('<x-local-time :at="$at" />', ['at' => Date::parse('2026-11-27 03:00:00', 'UTC')])
        ->assertSee('Nov 27, 2026 10:00');
});

test('reporting to Anica is off until it is turned on', function () {
    Livewire::test('pages::settings.backups')
        ->assertSeeHtmlInOrder(['data-test="reporting-card"', 'data-test="reporting-logo"', 'Set &amp; Forget', 'data-test="report-status"'])
        ->assertSeeHtml('id="reporting"')
        ->assertSeeHtml('alt="Anica"')
        ->assertSet('reportStatus', false)
        ->assertSee('Report backup status to Anica')
        ->assertSee('Set & Forget')
        ->assertSee('Set the container once, see your backup status directly on anica.jp')
        ->assertSee('Only your backup status is reported. No data, personal information or container diagnostics are sent to Anica.')
        ->assertSeeHtmlInOrder(['data-test="report-status"', 'data-test="reporting-anica-step"', 'data-test="reporting-disclaimer"'])
        ->assertSee('Both, this and anicpy status in your account settings on anica.jp have to be turned on.')
        ->assertSee('Works only for accounts connected through Anica, not for other providers.');

    expect(app(BackupSettings::class)->reportsStatusToAnica())->toBeFalse();
});

test('turning reporting on and off is saved with the other settings', function () {
    Livewire::test('pages::settings.backups')
        ->set('reportStatus', true)
        ->call('save')
        ->assertHasNoErrors();

    expect((new BackupSettings)->reportsStatusToAnica())->toBeTrue();

    Livewire::test('pages::settings.backups')
        ->assertSet('reportStatus', true)
        ->set('reportStatus', false)
        ->call('save');

    expect((new BackupSettings)->reportsStatusToAnica())->toBeFalse();
});

test('names the connected Anica accounts that must be connected again before they can report', function () {
    $old = Connection::factory()->create(['provider' => 'anica', 'username' => 'old-account']);
    Credential::factory()->for($old)->create(['scopes' => ['account:read']]);
    $ready = Connection::factory()->create(['provider' => 'anica', 'username' => 'ready-account']);
    Credential::factory()->for($ready)->create(['scopes' => ['public:read', 'account:read', 'anicpy:status']]);
    $stopped = Connection::factory()->disconnected()->create(['provider' => 'anica', 'username' => 'stopped-account']);

    Livewire::test('pages::settings.backups')
        ->assertSeeHtml('data-test="reconnect-to-report"')
        ->assertSee('old-account must be connected again once before it can report')
        ->assertDontSee('ready-account')
        ->assertDontSee('stopped-account');
});

test('says nothing about reconnecting when every Anica account can report', function () {
    $ready = Connection::factory()->create(['provider' => 'anica']);
    Credential::factory()->for($ready)->create(['scopes' => ['public:read', 'account:read', 'anicpy:status']]);

    Livewire::test('pages::settings.backups')->assertDontSeeHtml('data-test="reconnect-to-report"');
});
