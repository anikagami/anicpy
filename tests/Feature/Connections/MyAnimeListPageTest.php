<?php

use App\Enums\ConnectionStatus;
use App\Models\Connection;
use App\Models\Credential;
use App\Models\ProviderConfiguration;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Support\ApplicationKey;

/**
 * Get the query parameters of the address a page sent the administrator to.
 *
 * @return array<string, string>
 */
function redirectQuery(string $url): array
{
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    return $query;
}

test('choosing MyAnimeList without a saved app goes to its setup page instead of opening a modal', function () {
    $this->actingAs(User::factory()->create());
    Http::preventStrayRequests();

    Livewire::test('pages::connections.index')
        ->call('startPairing', 'mal')
        ->assertRedirectContains('/connections/myanimelist')
        ->assertNotDispatched('modal-show')
        ->assertNotDispatched('leaving-for-provider');

    Http::assertNothingSent();
    expect(session()->has('oauth.pending'))->toBeFalse();
});

test('reconnecting a MyAnimeList account without a saved app goes to the setup page for that account', function () {
    $this->actingAs(User::factory()->create());
    $connection = Connection::factory()->reauthorizationRequired()->create(['provider' => 'mal']);

    Livewire::test('pages::connections.index')
        ->call('startReconnect', $connection->uuid)
        ->assertRedirectContains("/connections/myanimelist?connection={$connection->uuid}");
});

test('the setup page is only for a signed-in administrator', function () {
    $this->get(route('connections.myanimelist'))->assertRedirect(route('login'));
});

test('the setup page shows the form for the app, with a public app chosen to begin with', function () {
    $this->actingAs(User::factory()->create());

    $this->get(route('connections.myanimelist'))
        ->assertOk()
        ->assertSeeLivewire('pages::connections.myanimelist')
        ->assertSee('Set up your MyAnimeList app')
        ->assertSee('https://myanimelist.net/apiconfig')
        ->assertSeeHtml('data-test="provider-app-form"')
        ->assertSeeHtml('data-test="app-type-other"')
        ->assertSeeHtml('data-test="app-type-web"')
        ->assertSeeHtml('data-test="client-id"')
        ->assertSeeHtml('data-test="callback-url"')
        ->assertDontSeeHtml('data-test="client-secret"')
        ->assertSeeHtml('href="'.route('connections.index').'"')
        ->assertSeeHtml('data-test="save-provider-app"')
        ->assertDontSee('Save and continue');

    Livewire::test('pages::connections.myanimelist')
        ->assertSet('appType', 'other')
        ->assertSet('clientId', '')
        ->assertSet('clientSecret', '')
        ->assertSet('reconnectingConnection', null)
        ->assertSet('callbackUrl', fn (string $url) => str_ends_with($url, '/oauth/mal/callback'));
});

test('the setup page walks through the app in two steps and gives the values to register, each with a copy button', function () {
    $this->actingAs(User::factory()->create());

    $html = Livewire::test('pages::connections.myanimelist')
        ->assertSee('1. Create the app on MyAnimeList')
        ->assertSee('2. Enter the app\'s details here')
        ->assertDontSee('Choose the kind of app')
        ->assertSeeHtml('data-test="field-app-name"')
        ->assertSeeHtml('data-test="field-app-type"')
        ->assertSeeHtml('data-test="field-app-description"')
        ->assertSeeHtml('data-test="field-redirect-url"')
        ->assertSeeHtml('data-test="field-homepage-url"')
        ->assertSee('My backup app')
        ->assertSee('My self hosted animelist backup app for my own use')
        ->assertDontSee('Anicpy')
        ->html();

    expect(substr_count($html, 'data-test="copy-button"'))->toBe(4);
});

test('the app type is chosen in the second step, directly above the redirect URL and the other details', function () {
    $this->actingAs(User::factory()->create());

    $html = Livewire::test('pages::connections.myanimelist')->html();
    $positions = array_map(
        fn (string $needle) => strpos($html, $needle),
        ['2. Enter the app', 'data-test="app-type"', 'data-test="callback-url"', 'data-test="client-id"'],
    );

    expect($positions)->not->toContain(false)
        ->and($positions)->toBe(collect($positions)->sort()->values()->all());
});

test('the description to register is within what MyAnimeList accepts', function () {
    $this->actingAs(User::factory()->create());

    $description = Livewire::test('pages::connections.myanimelist')->instance()->appDescription;

    expect(strlen($description))->toBeGreaterThanOrEqual(50)->toBeLessThanOrEqual(500)
        ->and($description)->toMatch('/^[A-Za-z ,.]+$/');
});

test('the homepage address to register is where this application is reached', function () {
    $this->actingAs(User::factory()->create());

    $page = Livewire::test('pages::connections.myanimelist');
    $homepage = $page->instance()->homepageUrl;

    expect(parse_url($homepage, PHP_URL_PATH))->toBe('/')
        ->and(parse_url($homepage, PHP_URL_HOST))->not->toBeEmpty();
    $page->assertSee($homepage);
});

test('the values to register follow the type and the redirect address that are chosen', function () {
    $this->actingAs(User::factory()->create());

    Livewire::test('pages::connections.myanimelist')
        ->assertSeeHtml('x-text="$wire.appType">other</span>')
        ->set('appType', 'web')
        ->assertSeeHtml('x-text="$wire.appType">web</span>')
        ->set('callbackUrl', 'https://backup.example.org/oauth/mal/callback')
        ->assertSeeHtml('x-text="$wire.callbackUrl">https://backup.example.org/oauth/mal/callback</span>');
});

test('saving a web app encrypts its secret and only saves, without sending the administrator to MyAnimeList', function () {
    $this->actingAs(User::factory()->create());
    Http::preventStrayRequests();

    $page = Livewire::test('pages::connections.myanimelist')
        ->set('appType', 'web')
        ->set('clientId', ' my-client ')
        ->set('clientSecret', 'my-secret')
        ->set('callbackUrl', 'https://backup.example.org/oauth/mal/callback')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('toast-show')
        ->assertDispatched('mal-app-saved')
        ->assertSet('clientSecret', 'my-secret');

    $app = ProviderConfiguration::query()->where('provider', 'mal')->sole();
    Http::assertNothingSent();
    expect($app->client_id)->toBe('my-client')
        ->and($app->client_secret)->toBe('my-secret')
        ->and($app->callback_url)->toBe('https://backup.example.org/oauth/mal/callback')
        ->and(DB::table('provider_configurations')->where('provider', 'mal')->value('client_secret'))->not->toContain('my-secret')
        ->and($page->effects)->not->toHaveKey('redirect')
        ->and(session()->has('oauth.pending'))->toBeFalse();
});

test('saving a public app needs no secret and only saves', function () {
    $this->actingAs(User::factory()->create());
    Http::preventStrayRequests();

    $page = Livewire::test('pages::connections.myanimelist')
        ->assertSet('appType', 'other')
        ->set('clientId', 'my-client')
        ->set('callbackUrl', 'https://backup.example.org/oauth/mal/callback')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('toast-show');

    $app = ProviderConfiguration::query()->where('provider', 'mal')->sole();
    expect($app->client_id)->toBe('my-client')
        ->and($app->hasStoredClientSecret())->toBeFalse()
        ->and($page->effects)->not->toHaveKey('redirect');
});

test('the secret field is only offered for the Web app type', function () {
    $this->actingAs(User::factory()->create());

    Livewire::test('pages::connections.myanimelist')
        ->assertDontSeeHtml('data-test="client-secret"')
        ->set('appType', 'web')
        ->assertSeeHtml('data-test="client-secret"')
        ->set('appType', 'other')
        ->assertDontSeeHtml('data-test="client-secret"');
});

test('a secret typed before switching to Other is not saved', function () {
    $this->actingAs(User::factory()->create());

    Livewire::test('pages::connections.myanimelist')
        ->set('appType', 'web')
        ->set('clientSecret', 'typed-then-dropped')
        ->set('appType', 'other')
        ->set('clientId', 'my-client')
        ->call('save')
        ->assertHasNoErrors();

    expect(ProviderConfiguration::query()->where('provider', 'mal')->sole()->hasStoredClientSecret())->toBeFalse();
});

test('refuses an app form that is incomplete or malformed and saves nothing', function (string $clientId, string $clientSecret, string $callbackUrl, string $message) {
    $this->actingAs(User::factory()->create());

    $page = Livewire::test('pages::connections.myanimelist')
        ->set('appType', 'web')
        ->set('clientId', $clientId)
        ->set('clientSecret', $clientSecret)
        ->set('callbackUrl', $callbackUrl)
        ->call('save')
        ->assertSee($message)
        ->assertNotDispatched('mal-app-saved');

    expect($page->effects)->not->toHaveKey('redirect')
        ->and(ProviderConfiguration::query()->where('provider', 'mal')->exists())->toBeFalse();
})->with([
    'no client ID' => ['', 'secret', 'https://backup.example.org/oauth/mal/callback', 'The client ID field is required.'],
    'no client secret' => ['client', '', 'https://backup.example.org/oauth/mal/callback', 'The client secret field is required.'],
    'no redirect URL' => ['client', 'secret', '', 'The redirect URL field is required.'],
    'a redirect URL that is not a URL' => ['client', 'secret', 'not a url', 'The redirect URL field must be a valid URL.'],
    'a redirect URL that is not a web address' => ['client', 'secret', 'ftp://backup.example.org/callback', 'The redirect URL field must be a valid URL.'],
]);

test('refuses an app type that is neither Web nor Other', function () {
    $this->actingAs(User::factory()->create());

    Livewire::test('pages::connections.myanimelist')
        ->set('appType', 'bogus')
        ->set('clientId', 'my-client')
        ->call('save')
        ->assertSee('The selected app type is invalid.');

    expect(ProviderConfiguration::query()->where('provider', 'mal')->exists())->toBeFalse();
});

test('shows what is saved, the secret included in the masked field, and saves what is changed', function () {
    $this->actingAs(User::factory()->create());
    ProviderConfiguration::factory()->oauthApp()->create();

    $page = Livewire::test('pages::connections.myanimelist')
        ->assertSet('appType', 'web')
        ->assertSet('clientId', 'client-id-1')
        ->assertSet('callbackUrl', 'https://anicpy.test/oauth/mal/callback')
        ->assertSet('clientSecret', 'client-secret-1')
        ->assertSee('Accounts connected with the previous app')
        ->set('clientId', 'client-id-2')
        ->set('clientSecret', 'new-secret')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('toast-show');

    $app = ProviderConfiguration::query()->where('provider', 'mal')->sole();
    expect($app->client_id)->toBe('client-id-2')
        ->and($app->client_secret)->toBe('new-secret')
        ->and($page->effects)->not->toHaveKey('redirect');
});

test('clearing the secret of a saved web app is refused and keeps the saved one', function () {
    $this->actingAs(User::factory()->create());
    ProviderConfiguration::factory()->oauthApp()->create();

    Livewire::test('pages::connections.myanimelist')
        ->set('clientSecret', '')
        ->call('save')
        ->assertSee('The client secret field is required.');

    expect(ProviderConfiguration::query()->where('provider', 'mal')->sole()->client_secret)->toBe('client-secret-1');
});

test('switching a saved web app to Other removes its secret', function () {
    $this->actingAs(User::factory()->create());
    ProviderConfiguration::factory()->oauthApp()->create();

    Livewire::test('pages::connections.myanimelist')
        ->assertSet('appType', 'web')
        ->set('appType', 'other')
        ->call('save')
        ->assertHasNoErrors();

    $app = ProviderConfiguration::query()->where('provider', 'mal')->sole();
    expect($app->hasStoredClientSecret())->toBeFalse()
        ->and($app->client_id)->toBe('client-id-1')
        ->and($app->isClientConfigured())->toBeTrue();
});

test('switching a saved public app to Web asks for a secret before anything is saved', function () {
    $this->actingAs(User::factory()->create());
    ProviderConfiguration::factory()->oauthApp()->withoutClientSecret()->create();

    $page = Livewire::test('pages::connections.myanimelist')
        ->assertSet('appType', 'other')
        ->assertSet('clientSecret', '')
        ->set('appType', 'web')
        ->call('save')
        ->assertSee('The client secret field is required.');

    expect($page->effects)->not->toHaveKey('redirect')
        ->and(ProviderConfiguration::query()->where('provider', 'mal')->sole()->hasStoredClientSecret())->toBeFalse();

    $page->set('clientSecret', 'now-with-secret')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('toast-show');

    expect(ProviderConfiguration::query()->where('provider', 'mal')->sole()->client_secret)->toBe('now-with-secret');
});

test('a saved secret that can no longer be read is asked for again', function () {
    $this->actingAs(User::factory()->create());
    ProviderConfiguration::factory()->oauthApp()->create();
    ApplicationKey::lose();

    Livewire::test('pages::connections.myanimelist')
        ->assertSet('appType', 'web')
        ->assertSet('clientId', 'client-id-1')
        ->call('save')
        ->assertSee('The client secret field is required.');
});

test('a page opened to reconnect an account says who it is for, and saving still only saves the app', function () {
    $this->actingAs(User::factory()->create());
    $connection = Connection::factory()->reauthorizationRequired()->create(['provider' => 'mal', 'username' => 'akira']);

    $page = Livewire::withQueryParams(['connection' => $connection->uuid])
        ->test('pages::connections.myanimelist')
        ->assertSet('reconnectingConnection', $connection->uuid)
        ->assertSee('Reconnect akira with your own app.')
        ->set('clientId', 'my-client')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('toast-show');

    expect($page->effects)->not->toHaveKey('redirect')
        ->and(session()->has('oauth.pending'))->toBeFalse()
        ->and(ProviderConfiguration::query()->where('provider', 'mal')->value('client_id'))->toBe('my-client');
});

test('a connection that is not a MyAnimeList account is ignored and the page adds an account instead', function (Closure $uuid) {
    $this->actingAs(User::factory()->create());

    Livewire::withQueryParams(['connection' => $uuid()])
        ->test('pages::connections.myanimelist')
        ->assertSet('reconnectingConnection', null)
        ->assertSee('Connect a MyAnimeList account with your own app.');
})->with([
    'an account of another provider' => [fn () => Connection::factory()->create(['provider' => 'anica'])->uuid],
    'a connection that does not exist' => [fn () => '00000000-0000-7000-8000-000000000000'],
]);

test('saving does not depend on the connection the page was opened for, so one removed meanwhile changes nothing', function () {
    $this->actingAs(User::factory()->create());
    $connection = Connection::factory()->reauthorizationRequired()->create(['provider' => 'mal']);

    $page = Livewire::withQueryParams(['connection' => $connection->uuid])
        ->test('pages::connections.myanimelist')
        ->set('clientId', 'my-client');
    $connection->delete();
    $page->call('save')->assertHasNoErrors()->assertDispatched('toast-show');

    expect($page->effects)->not->toHaveKey('redirect')
        ->and(ProviderConfiguration::query()->where('provider', 'mal')->value('client_id'))->toBe('my-client');
});

/**
 * Get the opening tag of the form's input with the given data-test marker.
 */
function inputTag(string $html, string $marker): string
{
    preg_match('~<input[^>]*data-test="'.preg_quote($marker, '~').'"[^>]*>~s', $html, $match);

    return $match[0] ?? '';
}

test('the client ID is masked, with a button to show it', function () {
    $this->actingAs(User::factory()->create());

    $html = Livewire::test('pages::connections.myanimelist')->html();

    expect(inputTag($html, 'client-id'))->toContain('type="password"')
        ->and(substr_count($html, 'Toggle password visibility'))->toBe(1);
});

test('the client secret is masked as well for a web app, each with its own button to show it', function () {
    $this->actingAs(User::factory()->create());

    $html = Livewire::test('pages::connections.myanimelist')->set('appType', 'web')->html();

    expect(inputTag($html, 'client-id'))->toContain('type="password"')
        ->and(inputTag($html, 'client-secret'))->toContain('type="password"')
        ->and(substr_count($html, 'Toggle password visibility'))->toBe(2);
});

test('a saved client ID is masked when the page opens', function () {
    $this->actingAs(User::factory()->create());
    ProviderConfiguration::factory()->oauthApp()->withoutClientSecret()->create();

    $html = Livewire::test('pages::connections.myanimelist')->assertSet('clientId', 'client-id-1')->html();

    expect(inputTag($html, 'client-id'))->toContain('type="password"');
});

test('the Reset button is only offered once an app is saved', function () {
    $this->actingAs(User::factory()->create());

    $this->get(route('connections.myanimelist'))->assertDontSeeHtml('data-test="reset-app"');

    ProviderConfiguration::query()->create(['provider' => 'mal', 'client_id' => 'my-client', 'callback_url' => 'https://backup.example.org/oauth/mal/callback']);

    $this->get(route('connections.myanimelist'))
        ->assertSeeHtml('data-test="reset-app"')
        ->assertSee('Are you sure you want to reset?')
        ->assertSee('Saved MyAnimeList app data will be deleted.');
});

test('resetting deletes the saved app, empties the form and keeps the connected accounts', function () {
    $this->actingAs(User::factory()->create());
    $connection = Connection::factory()->create(['provider' => 'mal']);
    ProviderConfiguration::query()->create(['provider' => 'mal', 'client_id' => 'my-client', 'client_secret' => 'my-secret', 'callback_url' => 'https://backup.example.org/oauth/mal/callback']);

    Livewire::test('pages::connections.myanimelist')
        ->assertSet('appType', 'web')
        ->call('resetApp')
        ->assertDispatched('mal-app-reset')
        ->assertDispatched('toast-show')
        ->assertSet('appType', 'other')
        ->assertSet('clientId', '')
        ->assertSet('callbackUrl', route('oauth.callback', ['provider' => 'mal']))
        ->assertDontSeeHtml('data-test="reset-app"');

    expect(ProviderConfiguration::query()->where('provider', 'mal')->exists())->toBeFalse()
        ->and($connection->fresh())->not->toBeNull();
});

test('an Add account button next to Save goes to the connections page to add an account, once an app is saved', function () {
    $this->actingAs(User::factory()->create());

    $this->get(route('connections.myanimelist'))->assertDontSeeHtml('data-test="add-account"');

    ProviderConfiguration::query()->create(['provider' => 'mal', 'client_id' => 'my-client', 'callback_url' => 'https://backup.example.org/oauth/mal/callback']);

    $this->get(route('connections.myanimelist'))
        ->assertSeeHtml('data-test="add-account"')
        ->assertSeeHtml('href="'.route('connections.index', ['add' => 1]).'"');

    Livewire::test('pages::connections.myanimelist')
        ->set('clientId', 'other-client')
        ->call('save')
        ->assertSeeHtml('data-test="add-account"');
});

test('the connections page opens the add account modal only when it is asked to', function () {
    $this->actingAs(User::factory()->create());

    $this->get(route('connections.index'))->assertDontSeeHtml('data-test="opens-add-account"');
    $this->get(route('connections.index', ['add' => 1]))->assertSeeHtml('data-test="opens-add-account"');
});

test('saving a changed client ID asks first when accounts are connected with the app, and saves nothing until they confirm', function () {
    $this->actingAs(User::factory()->create());
    $app = ProviderConfiguration::factory()->oauthApp()->create();
    $account = Connection::factory()->create(['provider' => 'mal']);
    Credential::factory()->for($account)->create();

    Livewire::test('pages::connections.myanimelist')
        ->set('clientId', 'client-id-2')
        ->call('save')
        ->assertDispatched('modal-show', name: 'change-client')
        ->assertNotDispatched('toast-show');

    expect($app->fresh()->client_id)->toBe('client-id-1')
        ->and($account->fresh()->status)->toBe(ConnectionStatus::Connected);
});

test('confirming a changed client ID saves the app and flags the MyAnimeList accounts connected with it, and no one else', function () {
    $this->actingAs(User::factory()->create());
    ProviderConfiguration::factory()->oauthApp()->create();
    $accounts = Connection::factory()->count(2)->create(['provider' => 'mal']);
    $accounts->each(fn (Connection $account) => Credential::factory()->for($account)->create());
    $otherProvider = Connection::factory()->create(['provider' => 'anilist']);

    Livewire::test('pages::connections.myanimelist')
        ->set('clientId', 'client-id-2')
        ->call('confirmSave')
        ->assertHasNoErrors()
        ->assertDispatched('modal-close', name: 'change-client')
        ->assertDispatched('toast-show', fn (string $event, array $params) => str_contains(json_encode($params), '2 accounts have to be reconnected'));

    expect(ProviderConfiguration::query()->where('provider', 'mal')->sole()->client_id)->toBe('client-id-2')
        ->and($otherProvider->fresh()->status)->toBe(ConnectionStatus::Connected);
    $accounts->each(function (Connection $account) {
        expect($account->fresh()->status)->toBe(ConnectionStatus::ReauthorizationRequired)
            ->and($account->credential()->sole()->refresh_token)->toBeNull();
    });
});

test('changing only the secret or the redirect URL saves at once and keeps the accounts connected', function () {
    $this->actingAs(User::factory()->create());
    ProviderConfiguration::factory()->oauthApp()->create();
    $account = Connection::factory()->create(['provider' => 'mal']);
    $credential = Credential::factory()->for($account)->create();

    Livewire::test('pages::connections.myanimelist')
        ->set('clientSecret', 'new-secret')
        ->set('callbackUrl', 'https://backup.example.org/oauth/mal/callback')
        ->call('save')
        ->assertNotDispatched('modal-show', name: 'change-client')
        ->assertDispatched('toast-show', fn (string $event, array $params) => ! str_contains(json_encode($params), 'reconnected'));

    $app = ProviderConfiguration::query()->where('provider', 'mal')->sole();
    expect($app->client_secret)->toBe('new-secret')
        ->and($app->callback_url)->toBe('https://backup.example.org/oauth/mal/callback')
        ->and($account->fresh()->status)->toBe(ConnectionStatus::Connected)
        ->and($credential->fresh()->refresh_token)->toBe($credential->refresh_token);
});

test('confirming with an incomplete form saves nothing and flags no one', function () {
    $this->actingAs(User::factory()->create());
    $app = ProviderConfiguration::factory()->oauthApp()->create();
    $account = Connection::factory()->create(['provider' => 'mal']);

    Livewire::test('pages::connections.myanimelist')
        ->set('clientId', '')
        ->call('confirmSave')
        ->assertHasErrors(['clientId' => 'required'])
        ->assertNotDispatched('toast-show');

    expect($app->fresh()->client_id)->toBe('client-id-1')
        ->and($account->fresh()->status)->toBe(ConnectionStatus::Connected);
});

test('resetting flags the MyAnimeList accounts connected with the app as needing reauthorization', function () {
    $this->actingAs(User::factory()->create());
    ProviderConfiguration::factory()->oauthApp()->create();
    $account = Connection::factory()->create(['provider' => 'mal']);
    Credential::factory()->for($account)->create();
    $otherProvider = Connection::factory()->create(['provider' => 'anilist']);

    Livewire::test('pages::connections.myanimelist')
        ->call('resetApp')
        ->assertDispatched('toast-show', fn (string $event, array $params) => str_contains(json_encode($params), '1 account has to be reconnected'));

    expect(ProviderConfiguration::query()->where('provider', 'mal')->exists())->toBeFalse()
        ->and($account->fresh()->status)->toBe(ConnectionStatus::ReauthorizationRequired)
        ->and($account->credential()->sole()->refresh_token)->toBeNull()
        ->and($otherProvider->fresh()->status)->toBe(ConnectionStatus::Connected);
});

test('the reset confirmation says how many connected accounts have to be reconnected, and stays quiet when there are none', function () {
    $this->actingAs(User::factory()->create());
    ProviderConfiguration::factory()->oauthApp()->create();

    $this->get(route('connections.myanimelist'))->assertDontSeeHtml('data-test="reset-reconnect-note"');

    Connection::factory()->count(2)->create(['provider' => 'mal']);

    $this->get(route('connections.myanimelist'))
        ->assertOk()
        ->assertSeeHtml('data-test="reset-reconnect-note"')
        ->assertSee('2 connected accounts have to be reconnected once an app is saved again.');
});
