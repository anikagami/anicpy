<?php

use App\Enums\ConnectionStatus;
use App\Events\ConnectionPaired;
use App\Integrations\Exceptions\ReauthorizationRequiredException;
use App\Integrations\StoredCredentialSupplier;
use App\Models\Connection;
use App\Models\Credential;
use App\Models\ProviderConfiguration;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Support\AniListFixtures;

test('choosing AniList without a saved client goes to its setup page, and reconnecting carries the account along', function () {
    $this->actingAs(User::factory()->create());
    Http::preventStrayRequests();
    $connection = Connection::factory()->reauthorizationRequired()->create(['provider' => 'anilist']);

    Livewire::test('pages::connections.index')
        ->call('startPairing', 'anilist')
        ->assertRedirectContains('/connections/anilist')
        ->call('startReconnect', $connection->uuid)
        ->assertRedirectContains("/connections/anilist?connection={$connection->uuid}");
    Http::assertNothingSent();
});

test('with a saved client, choosing AniList sends the administrator to AniList', function () {
    $this->actingAs(User::factory()->create());
    ProviderConfiguration::factory()->oauthApp('anilist')->create();

    Livewire::test('pages::connections.index')
        ->call('startPairing', 'anilist')
        ->assertRedirectContains('https://anilist.co/api/v2/oauth/authorize?client_id=client-id-1');
});

test('the setup page gives the two values to register and takes the client ID and secret', function () {
    $this->actingAs(User::factory()->create());

    $this->get(route('connections.anilist'))
        ->assertOk()
        ->assertSee('Set up your AniList client')
        ->assertSee('https://anilist.co/settings/developer')
        ->assertSeeHtml('data-test="field-app-name"')
        ->assertSeeHtml('data-test="field-redirect-url"')
        ->assertSeeHtml('data-test="client-id"')
        ->assertSeeHtml('data-test="client-secret"')
        ->assertDontSeeHtml('data-test="app-type"');

    Livewire::test('pages::connections.anilist')
        ->assertSet('callbackUrl', fn (string $url) => str_ends_with($url, '/oauth/anilist/callback'));
});

test('saving the client needs a secret, encrypts it and only saves', function () {
    $this->actingAs(User::factory()->create());
    Http::preventStrayRequests();

    Livewire::test('pages::connections.anilist')
        ->set('clientId', ' my-client ')
        ->set('callbackUrl', 'https://backup.example.org/oauth/anilist/callback')
        ->call('save')
        ->assertHasErrors(['clientSecret' => 'required'])
        ->set('clientSecret', 'my-secret')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('anilist-app-saved')
        ->assertSet('clientSecret', 'my-secret');

    $client = ProviderConfiguration::query()->where('provider', 'anilist')->sole();
    expect($client->client_id)->toBe('my-client')
        ->and($client->client_secret)->toBe('my-secret')
        ->and(DB::table('provider_configurations')->where('provider', 'anilist')->value('client_secret'))->not->toContain('my-secret');
    Http::assertNothingSent();
});

test('shows the saved secret in the masked field, and refuses to clear it', function () {
    $this->actingAs(User::factory()->create());
    ProviderConfiguration::factory()->oauthApp('anilist')->create();

    Livewire::test('pages::connections.anilist')
        ->assertSet('clientId', 'client-id-1')
        ->assertSet('clientSecret', 'client-secret-1')
        ->assertSeeHtml('type="password"')
        ->set('clientSecret', '')
        ->call('save')
        ->assertHasErrors(['clientSecret' => 'required']);

    expect(ProviderConfiguration::query()->where('provider', 'anilist')->sole()->client_secret)->toBe('client-secret-1');
});

test('resetting deletes the saved client', function () {
    $this->actingAs(User::factory()->create());
    ProviderConfiguration::factory()->oauthApp('anilist')->create();

    Livewire::test('pages::connections.anilist')
        ->call('resetApp')
        ->assertDispatched('anilist-app-reset')
        ->assertSet('clientId', '');

    expect(ProviderConfiguration::query()->where('provider', 'anilist')->exists())->toBeFalse();
});

test('coming back from AniList connects the account, which then expires a year later without a refresh token', function () {
    Event::fake([ConnectionPaired::class]);
    ProviderConfiguration::factory()->oauthApp('anilist')->create();
    Http::preventStrayRequests();
    Http::fake([
        'anilist.co/api/v2/oauth/token' => Http::response(AniListFixtures::tokens()),
        'graphql.anilist.co' => Http::response(AniListFixtures::viewer()),
    ]);
    $state = str_repeat('s', 40);

    $this->actingAs(User::factory()->create())
        ->withSession(["oauth.pending.{$state}" => ['provider' => 'anilist', 'code_verifier' => 'unused', 'connection' => null]])
        ->get(route('oauth.callback', ['provider' => 'anilist', 'state' => $state, 'code' => 'code-1']))
        ->assertRedirect(route('connections.index'))
        ->assertSessionHas('pairingNotice', 'Connected the AniList account akira.');

    $connection = Connection::query()->sole();
    $credential = Credential::query()->sole();
    expect($connection->provider)->toBe('anilist')
        ->and($connection->provider_user_id)->toBe('4242')
        ->and($credential->token)->toBe('access-token-1')
        ->and($credential->refresh_token)->toBeNull();
    Http::assertSent(fn (Request $request) => $request->url() === 'https://anilist.co/api/v2/oauth/token' && $request['code'] === 'code-1');

    $this->travel(366)->days();

    expect(fn () => app(StoredCredentialSupplier::class)->usableCredentials($connection))
        ->toThrow(ReauthorizationRequiredException::class, 'cannot be renewed');
    expect($connection->fresh()->status)->toBe(ConnectionStatus::ReauthorizationRequired);
});

test('the sidebar shows AniList under Connections only once its client is saved', function () {
    $this->actingAs(User::factory()->create());

    $this->get(route('dashboard'))->assertOk()->assertSeeHtml('x-data="{ saved: false, afterMal: false }"');

    ProviderConfiguration::factory()->oauthApp('anilist')->create();

    $this->get(route('dashboard'))
        ->assertOk()
        ->assertSeeHtmlInOrder(['href="'.route('connections.index').'"', 'href="'.route('connections.anilist').'"', 'href="'.route('anime-list.index').'"'])
        ->assertSeeHtml('data-test="sidebar-anilist"')
        ->assertSeeHtml('x-data="{ saved: true, afterMal: false }"');
});

test('saving a changed client ID asks first when accounts are connected with the client, and saves nothing until they confirm', function () {
    $this->actingAs(User::factory()->create());
    $client = ProviderConfiguration::factory()->oauthApp('anilist')->create();
    $account = Connection::factory()->create(['provider' => 'anilist']);

    Livewire::test('pages::connections.anilist')
        ->set('clientId', 'client-id-2')
        ->call('save')
        ->assertDispatched('modal-show', name: 'change-client')
        ->assertNotDispatched('toast-show');

    expect($client->fresh()->client_id)->toBe('client-id-1')
        ->and($account->fresh()->status)->toBe(ConnectionStatus::Connected);
});

test('confirming a changed client ID saves the client and flags the AniList accounts connected with it, and no one else', function () {
    $this->actingAs(User::factory()->create());
    ProviderConfiguration::factory()->oauthApp('anilist')->create();
    $account = Connection::factory()->create(['provider' => 'anilist']);
    $otherProvider = Connection::factory()->create(['provider' => 'mal']);

    Livewire::test('pages::connections.anilist')
        ->set('clientId', 'client-id-2')
        ->call('confirmSave')
        ->assertHasNoErrors()
        ->assertDispatched('modal-close', name: 'change-client')
        ->assertDispatched('toast-show', fn (string $event, array $params) => str_contains(json_encode($params), '1 account has to be reconnected'));

    expect(ProviderConfiguration::query()->where('provider', 'anilist')->sole()->client_id)->toBe('client-id-2')
        ->and($account->fresh()->status)->toBe(ConnectionStatus::ReauthorizationRequired)
        ->and($otherProvider->fresh()->status)->toBe(ConnectionStatus::Connected);
});

test('changing only the secret or the redirect URL saves at once and keeps the accounts connected', function () {
    $this->actingAs(User::factory()->create());
    ProviderConfiguration::factory()->oauthApp('anilist')->create();
    $account = Connection::factory()->create(['provider' => 'anilist']);

    Livewire::test('pages::connections.anilist')
        ->set('clientSecret', 'new-secret')
        ->set('callbackUrl', 'https://backup.example.org/oauth/anilist/callback')
        ->call('save')
        ->assertNotDispatched('modal-show', name: 'change-client')
        ->assertDispatched('toast-show', fn (string $event, array $params) => ! str_contains(json_encode($params), 'reconnected'));

    $client = ProviderConfiguration::query()->where('provider', 'anilist')->sole();
    expect($client->client_secret)->toBe('new-secret')
        ->and($client->callback_url)->toBe('https://backup.example.org/oauth/anilist/callback')
        ->and($account->fresh()->status)->toBe(ConnectionStatus::Connected);
});

test('confirming with an incomplete form saves nothing and flags no one', function () {
    $this->actingAs(User::factory()->create());
    $client = ProviderConfiguration::factory()->oauthApp('anilist')->create();
    $account = Connection::factory()->create(['provider' => 'anilist']);

    Livewire::test('pages::connections.anilist')
        ->set('clientSecret', '')
        ->call('confirmSave')
        ->assertHasErrors(['clientSecret' => 'required'])
        ->assertNotDispatched('toast-show');

    expect($client->fresh()->client_id)->toBe('client-id-1')
        ->and($account->fresh()->status)->toBe(ConnectionStatus::Connected);
});

test('resetting flags the AniList accounts connected with the client as needing reauthorization', function () {
    $this->actingAs(User::factory()->create());
    ProviderConfiguration::factory()->oauthApp('anilist')->create();
    $account = Connection::factory()->create(['provider' => 'anilist']);
    $otherProvider = Connection::factory()->create(['provider' => 'mal']);

    $this->get(route('connections.anilist'))
        ->assertSee('1 connected account has to be reconnected once a client is saved again.');

    Livewire::test('pages::connections.anilist')
        ->call('resetApp')
        ->assertDispatched('toast-show', fn (string $event, array $params) => str_contains(json_encode($params), '1 account has to be reconnected'));

    expect(ProviderConfiguration::query()->where('provider', 'anilist')->exists())->toBeFalse()
        ->and($account->fresh()->status)->toBe(ConnectionStatus::ReauthorizationRequired)
        ->and($otherProvider->fresh()->status)->toBe(ConnectionStatus::Connected);
});
