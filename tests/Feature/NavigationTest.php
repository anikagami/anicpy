<?php

use App\Enums\ConnectionStatus;
use App\Models\Connection;
use App\Models\ProviderConfiguration;
use App\Models\User;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\Archives;
use Tests\Support\CanonicalEntries;

dataset('protected pages', [
    'dashboard' => 'dashboard',
    'connections' => 'connections.index',
    'anime list' => 'anime-list.index',
    'manga list' => 'manga-list.index',
    'snapshots' => 'snapshots.index',
    'snapshot comparison' => 'snapshots.compare',
    'synchronization history' => 'sync-history.index',
    'settings' => 'profile.edit',
    'backup settings' => 'backup-settings.edit',
]);

test('guests are redirected to the login page', function (string $routeName) {
    $this->get(route($routeName))->assertRedirect(route('login'));
})->with('protected pages');

test('the administrator can open every section', function (string $routeName) {
    $this->actingAs(User::factory()->create());

    $this->get(route($routeName))->assertOk();
})->with('protected pages');

test('the sidebar links to every section', function () {
    $this->actingAs(User::factory()->create());

    $this->get(route('dashboard'))
        ->assertOk()
        ->assertSeeInOrder([
            'Dashboard',
            'Connections',
            'Anime list',
            'Manga list',
            'Snapshots',
            'Synchronization history',
            'Account',
            'Settings',
            'Log out',
        ])
        ->assertSee('href="'.route('connections.index').'"', false)
        ->assertSee('href="'.route('anime-list.index').'"', false)
        ->assertSee('href="'.route('manga-list.index').'"', false)
        ->assertSee('href="'.route('snapshots.index').'"', false)
        ->assertSee('href="'.route('sync-history.index').'"', false)
        ->assertSee('href="'.route('profile.edit').'"', false);
});

/**
 * Get the opening tag of the sidebar link to the given address.
 */
function sidebarLink(string $html, string $href): string
{
    preg_match('~<a\b[^>]*href="'.preg_quote($href, '~').'"[^>]*>~s', $html, $match);

    return $match[0] ?? '';
}

test('the sidebar shows MyAnimeList under Connections once its app is saved', function () {
    $this->actingAs(User::factory()->create());
    ProviderConfiguration::factory()->oauthApp()->create();

    $this->get(route('dashboard'))
        ->assertOk()
        ->assertSeeHtmlInOrder([
            'href="'.route('connections.index').'"',
            'href="'.route('connections.myanimelist').'"',
            'href="'.route('anime-list.index').'"',
        ])
        ->assertSeeHtml('data-test="sidebar-myanimelist"')
        ->assertSeeHtml('x-data="{ saved: true }"');
});

test('the sidebar holds MyAnimeList back until its app is saved', function (?Closure $arrange) {
    $this->actingAs(User::factory()->create());

    if ($arrange !== null) {
        $arrange();
    }

    $this->get(route('dashboard'))
        ->assertOk()
        ->assertSeeHtml('x-data="{ saved: false }"');
})->with([
    'no app saved at all' => [null],
    'an app row without a client ID' => [fn () => ProviderConfiguration::factory()->create(['provider' => 'mal', 'client_id' => null])],
]);

test('only MyAnimeList is highlighted in the sidebar on its own page, and only Connections on the connections page', function (string $page, string $current, string $other) {
    $this->actingAs(User::factory()->create());
    ProviderConfiguration::factory()->oauthApp()->create();

    $html = $this->get(route($page))->assertOk()->getContent();

    expect(sidebarLink($html, route($current)))->toContain('data-current="data-current"')
        ->and(sidebarLink($html, route($other)))->not->toContain('data-current="data-current"');
})->with([
    'on the MyAnimeList page' => ['connections.myanimelist', 'connections.myanimelist', 'connections.index'],
    'on the connections page' => ['connections.index', 'connections.index', 'connections.myanimelist'],
    'on the anime list page' => ['anime-list.index', 'anime-list.index', 'manga-list.index'],
    'on the manga list page' => ['manga-list.index', 'manga-list.index', 'anime-list.index'],
]);

test('the sidebar has Settings and Log out in an Account category, with no avatar menu', function () {
    $this->actingAs(User::factory()->create());

    $content = $this->get(route('dashboard'))->assertOk()->getContent();

    $insideTheForm = '(?:(?!</form>).)*?';

    expect($content)->toMatch('~<form method="POST" action="'.preg_quote(route('logout'), '~').'">'.$insideTheForm.'name="_token"'.$insideTheForm.'type="submit"'.$insideTheForm.'data-test="logout-button"~s')
        ->and($content)->not->toContain('data-test="sidebar-menu-button"')
        ->and($content)->not->toContain('data-flux-sidebar-profile');
});

test('the sidebar lets the mouse wheel scroll the page instead of trapping it', function () {
    $this->actingAs(User::factory()->create());

    expect($this->get(route('dashboard'))->assertOk()->getContent())->toMatch('~<ui-sidebar[^>]*overscroll-auto!~');
});

test('the sidebar shows the logo with anicpy under it, and both link to the dashboard', function () {
    $this->actingAs(User::factory()->create());

    $content = $this->get(route('dashboard'))->assertOk()->getContent();

    expect($content)->toMatch('~<a href="'.preg_quote(route('dashboard'), '~').'"[^>]*data-test="sidebar-logo"[^>]*>\s*<img src="'.preg_quote(asset('logo.png'), '~').'"[^>]*>\s*<span[^>]*data-test="sidebar-logo-text"[^>]*>ani<span class="text-accent-content">cpy</span></span>~')
        ->and($content)->not->toContain('data-flux-sidebar-brand');
});

test('the sidebar has a theme switcher above the logo with light, dark and system', function () {
    $this->actingAs(User::factory()->create());

    $content = $this->get(route('dashboard'))->assertOk()->getContent();

    expect($content)->toMatch('~data-test="theme-switcher".*?value="light"[^>]*aria-label="Light".*?value="dark"[^>]*aria-label="Dark".*?value="system"[^>]*aria-label="System".*?data-test="sidebar-logo"~s')
        ->and($content)->toContain('x-model="$flux.appearance"');
});

test('state-changing web requests are rejected without a CSRF token', function () {
    app()->bind(PreventRequestForgery::class, fn ($app) => new class($app, $app->make(Encrypter::class)) extends PreventRequestForgery
    {
        protected function runningUnitTests()
        {
            return false;
        }
    });

    $this->actingAs(User::factory()->create());

    $this->post(route('logout'))->assertStatus(419);
    $this->assertAuthenticated();

    $this->withSession(['_token' => 'valid-token'])
        ->post(route('logout'), ['_token' => 'valid-token'])
        ->assertRedirect();
    $this->assertGuest();
});

test('a signed-out session cannot run a management action from a page it loaded while signed in', function (string $routeName, string $method) {
    Storage::fake('backups');
    $connection = Connection::factory()->create();
    $snapshot = Archives::store($connection, CanonicalEntries::populatedList(), '2026-11-27 03:00:00');
    $this->actingAs(User::factory()->create());
    $page = $this->get(route($routeName))->assertOk()->getContent();
    preg_match('/wire:snapshot="([^"]+)"/', $page, $found);
    $this->post(route('logout'));
    $this->assertGuest();

    $this->postJson(Livewire::getUpdateUri(), ['components' => [[
        'snapshot' => html_entity_decode($found[1]),
        'updates' => [],
        'calls' => [['path' => '', 'method' => $method, 'params' => [$method === 'disconnect' ? $connection->uuid : $snapshot->uuid]]],
    ]]], ['X-Livewire' => 'true'])->assertUnauthorized();

    expect($connection->refresh()->status)->toBe(ConnectionStatus::Connected);
    $this->assertModelExists($snapshot);
})->with([
    'disconnecting an account' => ['connections.index', 'disconnect'],
    'deleting a snapshot' => ['snapshots.index', 'deleteSnapshot'],
]);
