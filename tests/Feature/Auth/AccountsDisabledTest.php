<?php

use App\Backup\BackupLock;
use App\Backup\BackupSettings;
use App\Enums\BackupSchedule;
use App\Models\Connection;
use App\Models\Snapshot;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\Archives;
use Tests\Support\CanonicalEntries;

beforeEach(function () {
    config(['auth.accounts_enabled' => false]);
});

/**
 * Read the accounts setting that the auth config file makes of the given ACCOUNT value, where null means it is not set.
 */
function accountsSettingFor(?string $value): bool
{
    $previous = ['env' => $_ENV['ACCOUNT'] ?? null, 'server' => $_SERVER['ACCOUNT'] ?? null, 'process' => getenv('ACCOUNT')];

    if ($value === null) {
        unset($_ENV['ACCOUNT'], $_SERVER['ACCOUNT']);
        putenv('ACCOUNT');
    } else {
        $_ENV['ACCOUNT'] = $_SERVER['ACCOUNT'] = $value;
        putenv("ACCOUNT={$value}");
    }

    try {
        return (require config_path('auth.php'))['accounts_enabled'];
    } finally {
        foreach (['env' => &$_ENV, 'server' => &$_SERVER] as $name => &$variables) {
            if ($previous[$name] === null) {
                unset($variables['ACCOUNT']);
            } else {
                $variables['ACCOUNT'] = $previous[$name];
            }
        }

        putenv($previous['process'] === false ? 'ACCOUNT' : "ACCOUNT={$previous['process']}");
    }
}

test('keeps the login on unless ACCOUNT is plainly turned off', function (?string $value, bool $accountsAreEnabled) {
    expect(accountsSettingFor($value))->toBe($accountsAreEnabled);
})->with([
    'not set' => [null, true],
    'true' => ['true', true],
    'one' => ['1', true],
    'left empty, as an unset variable of a compose file' => ['', true],
    'a typo of true' => ['ture', true],
    'a word that means nothing' => ['disabled', true],
    'false' => ['false', false],
    'false in capitals' => ['FALSE', false],
    'false in brackets' => ['(false)', false],
    'zero' => ['0', false],
    'no' => ['no', false],
    'off' => ['off', false],
]);

test('opens every section without signing in', function (string $routeName) {
    $this->get(route($routeName))->assertOk();

    $this->assertGuest();
})->with([
    'dashboard' => 'dashboard',
    'connections' => 'connections.index',
    'anime list' => 'anime-list.index',
    'manga list' => 'manga-list.index',
    'snapshots' => 'snapshots.index',
    'snapshot comparison' => 'snapshots.compare',
    'synchronization history' => 'sync-history.index',
    'backup settings' => 'backup-settings.edit',
    'appearance settings' => 'appearance.edit',
]);

test('runs a management action from a page that was never signed in to', function () {
    Storage::fake('backups');
    $connection = Connection::factory()->create();
    $snapshot = Archives::store($connection, CanonicalEntries::populatedList(), '2026-11-27 03:00:00');
    $page = $this->get(route('snapshots.index'))->assertOk()->getContent();
    preg_match('/wire:snapshot="([^"]+)"/', $page, $found);

    $this->postJson(Livewire::getUpdateUri(), ['components' => [[
        'snapshot' => html_entity_decode($found[1]),
        'updates' => [],
        'calls' => [['path' => '', 'method' => 'deleteSnapshot', 'params' => [$snapshot->uuid]]],
    ]]], ['X-Livewire' => 'true'])->assertOk();

    $this->assertModelMissing($snapshot);
});

test('sends the bare address to the dashboard', function () {
    $this->get(route('home'))->assertRedirect(route('dashboard'));
});

test('sends the bare settings address to the backup settings, and to the profile once accounts are on', function () {
    $this->get('/settings')->assertRedirect(route('backup-settings.edit'));

    config(['auth.accounts_enabled' => true]);
    $this->actingAs(User::factory()->create());

    $this->get('/settings')->assertRedirect(route('profile.edit'));
});

test('has no login, registration, password confirmation, logout or two-factor route', function (string $method, string $uri) {
    $this->call($method, $uri)->assertNotFound();
})->with([
    'the login page' => ['GET', '/login'],
    'the login' => ['POST', '/login'],
    'the registration page' => ['GET', '/register'],
    'the password confirmation page' => ['GET', '/user/confirm-password'],
    'the password confirmation' => ['POST', '/user/confirm-password'],
    'the two-factor challenge' => ['GET', '/two-factor-challenge'],
    'the logout' => ['POST', '/logout'],
]);

test('does not let the first visitor register as the administrator', function () {
    $this->post('/register', [
        'name' => 'Anime Admin',
        'email' => 'admin@example.com',
        'password' => 'ALongPassword1',
        'password_confirmation' => 'ALongPassword1',
    ])->assertNotFound();

    $this->assertGuest();
    expect(User::query()->count())->toBe(0);
});

test('has no profile or security page', function (string $routeName) {
    $this->get(route($routeName))->assertNotFound();
})->with([
    'profile' => 'profile.edit',
    'security' => 'security.edit',
]);

test('shows no account menu, logout button or profile link, and points Settings at the backup settings', function () {
    $content = $this->get(route('dashboard'))->assertOk()->getContent();

    expect($content)->not->toContain('data-test="logout-button"')
        ->and($content)->not->toContain('Log out')
        ->and($content)->not->toContain('data-flux-profile')
        ->and($content)->not->toContain('href="'.route('profile.edit').'"')
        ->and($content)->toContain('href="'.route('backup-settings.edit').'"');
});

test('lists only the backup and appearance settings', function () {
    $this->get(route('backup-settings.edit'))
        ->assertOk()
        ->assertSeeHtml('href="'.route('backup-settings.edit').'"')
        ->assertSeeHtml('href="'.route('appearance.edit').'"')
        ->assertDontSeeHtml('href="'.route('profile.edit').'"')
        ->assertDontSeeHtml('href="'.route('security.edit').'"');
});

test('lists the profile and security settings once accounts are on', function () {
    config(['auth.accounts_enabled' => true]);
    $this->actingAs(User::factory()->create());

    $this->get(route('backup-settings.edit'))
        ->assertOk()
        ->assertSeeHtml('href="'.route('profile.edit').'"')
        ->assertSeeHtml('href="'.route('security.edit').'"');
});

test('shows a danger zone with a button to delete all data at the bottom of the backup settings', function () {
    $this->get(route('backup-settings.edit'))
        ->assertOk()
        ->assertSeeHtmlInOrder([
            'data-test="backup-settings"',
            'data-test="danger-zone"',
            'data-test="delete-all-data-button"',
        ])
        ->assertSeeHtml('data-test="confirm-delete-all-data"');
});

test('shows no danger zone once accounts are on', function () {
    config(['auth.accounts_enabled' => true]);
    $this->actingAs(User::factory()->create());

    $this->get(route('backup-settings.edit'))
        ->assertOk()
        ->assertDontSeeHtml('data-test="danger-zone"')
        ->assertDontSee('Delete all data');
});

test('counts what deleting all data takes with it in the confirmation', function () {
    $connection = Connection::factory()->create();
    Snapshot::factory()->for($connection)->create(['size_bytes' => 2048]);

    $this->get(route('backup-settings.edit'))
        ->assertOk()
        ->assertSee('1 connected account, with its stored credentials and run history.')
        ->assertSee('1 snapshot (2.0 KB) and all of its files.');
});

test('deletes all data from the backup settings and says so', function () {
    Storage::fake('backups');
    $connection = Connection::factory()->create();
    $snapshot = Archives::store($connection, CanonicalEntries::populatedList(), '2026-11-27 03:00:00');

    Livewire::test('pages::settings.backups')
        ->call('deleteAllData')
        ->assertHasNoErrors()
        ->assertDispatched('toast-show');

    expect(Connection::query()->count())->toBe(0);
    $this->assertModelMissing($snapshot);
    expect(Storage::disk('backups')->exists($snapshot->path))->toBeFalse();
});

test('shows the default settings in the form after deleting all data, so saving it does not bring the old ones back', function () {
    Storage::fake('backups');
    app(BackupSettings::class)->save('Asia/Jakarta', BackupSchedule::Monthly, 12, 365);

    Livewire::test('pages::settings.backups')
        ->assertSet('timezone', 'Asia/Jakarta')
        ->call('deleteAllData')
        ->assertSet('timezone', 'UTC')
        ->assertSet('schedule', 'weekly')
        ->assertSet('keepLast', '3')
        ->assertSet('maxAgeDays', '');
});

test('keeps everything and names the account when a backup is running', function () {
    Storage::fake('backups');
    $connection = Connection::factory()->create(['username' => 'busy-account']);
    $lock = app(BackupLock::class)->for($connection);
    $lock->get();

    Livewire::test('pages::settings.backups')
        ->call('deleteAllData')
        ->assertHasErrors('deletion')
        ->assertSee('A backup of busy-account is running, so nothing more was deleted.');

    $this->assertModelExists($connection);

    $lock->release();
});

test('refuses to delete all data once accounts are on', function () {
    Storage::fake('backups');
    config(['auth.accounts_enabled' => true]);
    $connection = Connection::factory()->create();

    Livewire::test('pages::settings.backups')
        ->call('deleteAllData')
        ->assertForbidden();

    $this->assertModelExists($connection);
});
