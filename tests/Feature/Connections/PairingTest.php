<?php

use App\Integrations\ProviderRegistry;
use App\Models\Connection;
use App\Models\Credential;
use App\Models\DeviceAuthorization;
use App\Models\Snapshot;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\AnicaFixtures;
use Tests\Support\FakeAnimeProvider;
use Tests\Support\FakeDeviceOAuthAuthentication;

beforeEach(function () {
    config()->set('integrations.anica.issuer_url', 'https://issuer.configured.test');
    config()->set('integrations.anica.api_url', 'https://api.configured.test/v9');
});

/**
 * Get the opening tag of the provider's tile in the add-account modal.
 */
function providerTile(string $html, string $identifier): string
{
    preg_match('~<button[^>]*data-test="provider-'.preg_quote($identifier, '~').'"[^>]*>~s', $html, $match);

    return $match[0] ?? '';
}

test('the connections page has one button that adds an account', function () {
    $this->actingAs(User::factory()->create());

    $this->get(route('connections.index'))
        ->assertOk()
        ->assertSeeHtml('data-test="add-account"')
        ->assertSee('Add account')
        ->assertDontSee('Add Anica account');
});

test('the add-account modal offers Anica, MyAnimeList and AniList to choose, each with its logo and name', function () {
    $this->actingAs(User::factory()->create());

    $page = Livewire::test('pages::connections.index')
        ->assertSee('Add an account')
        ->assertSeeInOrder(['Anica', 'MyAnimeList', 'AniList'])
        ->assertSeeHtml('src="'.asset('anica.png').'"')
        ->assertSeeHtml('src="'.asset('anilist.png').'"')
        ->assertSeeHtml('src="'.asset('mal.png').'"');
    $html = $page->html();

    expect(providerTile($html, 'anica'))->toContain('wire:click="startPairing(')->not->toContain(' disabled')
        ->and(providerTile($html, 'mal'))->toContain('wire:click="startPairing(')->not->toContain(' disabled')
        ->and(providerTile($html, 'anilist'))->toContain('wire:click="startPairing(')->not->toContain(' disabled')->not->toContain('grayscale');
});

/**
 * Get the whole markup of the provider's tile in the add-account modal.
 */
function providerTileMarkup(string $html, string $identifier): string
{
    preg_match('~<button[^>]*data-test="provider-'.preg_quote($identifier, '~').'".*?</button>~s', $html, $match);

    return $match[0] ?? '';
}

test('puts a spinner over the provider that was chosen while its code is fetched, and blocks other clicks', function () {
    $this->actingAs(User::factory()->create());
    $html = Livewire::test('pages::connections.index')->html();

    expect(providerTileMarkup($html, 'anica'))
        ->toMatch('~<span[^>]*wire:loading\.flex[^>]*wire:target="startPairing\(.anica.\)"[^>]*data-test="provider-loading-anica"~')
        ->toContain('Contacting Anica…')
        ->and(providerTileMarkup($html, 'mal'))->toContain('Contacting MyAnimeList…')
        ->and(providerTileMarkup($html, 'anilist'))->toContain('Contacting AniList…')
        ->and($html)->toContain('wire:loading.class="pointer-events-none"');
});

test('points out Anica with a bold name, sparkles and the line Easy Connect!, and leaves the other providers plain', function () {
    $this->actingAs(User::factory()->create());
    $html = Livewire::test('pages::connections.index')->html();

    expect(providerTileMarkup($html, 'anica'))
        ->toMatch('~<span class="[^"]*font-bold[^"]*">Anica</span>~')
        ->toContain('data-test="provider-tagline-anica"')
        ->toContain('Easy Connect!')
        ->toContain('data-test="provider-sparkles-anica"')
        ->and(providerTileMarkup($html, 'anilist'))->not->toContain('Easy Connect!')->not->toContain('sparkles')->not->toContain('font-bold')
        ->and(providerTileMarkup($html, 'mal'))->not->toContain('Easy Connect!')->not->toContain('sparkles')->not->toContain('font-bold');
});

test('a registered provider is offered once, as a real choice', function () {
    $this->actingAs(User::factory()->create());
    app(ProviderRegistry::class)->register('another', fn () => new FakeAnimeProvider('another'), fn () => new FakeDeviceOAuthAuthentication);

    $html = Livewire::test('pages::connections.index')->html();

    expect(providerTile($html, 'another'))->toContain('wire:click="startPairing(')->not->toContain(' disabled')
        ->and(substr_count($html, 'data-test="provider-another"'))->toBe(1)
        ->and(substr_count($html, 'data-test="provider-anilist"'))->toBe(1);
});

test('the add-account modal cannot be dismissed by clicking outside or pressing escape, and discards a pairing when it is closed', function () {
    $this->actingAs(User::factory()->create());

    Livewire::test('pages::connections.index')
        ->assertSeeHtml('disable-click-outside')
        ->assertSeeHtml('disable-escape')
        ->assertSeeHtml('wire:close="dismissPairing"');
});

test('starting a pairing displays the user code and the verification address but never the device code', function () {
    $this->actingAs(User::factory()->create());
    Http::preventStrayRequests();
    Http::fake(['issuer.configured.test/oauth2/device/code' => Http::response(AnicaFixtures::deviceCode())]);

    Livewire::test('pages::connections.index')
        ->call('startPairing', 'anica')
        ->assertHasNoErrors()
        ->assertSee('ABCD-1234')
        ->assertSee('https://issuer.configured.test/oauth2/device')
        ->assertSee('https://issuer.configured.test/oauth2/device?user_code=ABCD-1234', false)
        ->assertSee('Approve the connection in Anica')
        ->assertDontSee('device-code-secret')
        ->assertDontSeeHtml('data-test="provider-choices"')
        ->assertNotDispatched('modal-close')
        ->assertNotDispatched('leaving-for-provider');
    expect(DeviceAuthorization::query()->count())->toBe(1);
});

test('lays the pairing out as the code, the link that opens the page, the wait with its expiry, and then the manual steps', function () {
    $this->actingAs(User::factory()->create());

    pairingPage()
        ->assertSeeInOrder([
            'Approve the connection in Anica',
            'ABCD-1234',
            'Open the Authentication page',
            'Waiting for your approval. This page checks automatically.',
            'The code expires',
            'Manual steps',
            'Sign in to the account you want to back up.',
            'Enter the code above and choose Allow.',
        ])
        ->assertDontSee('Letter case')
        ->assertDontSee('Open the page with the code filled in');
});

test('shows the code with a hyphen in the middle when the provider sends it without one', function () {
    $this->actingAs(User::factory()->create());
    Http::preventStrayRequests();
    Http::fake(['issuer.configured.test/oauth2/device/code' => Http::response(AnicaFixtures::deviceCode(['user_code' => 'ABCD1234']))]);

    $html = Livewire::test('pages::connections.index')->call('startPairing', 'anica')->html();
    preg_match('~data-test="user-code">([^<]*)<~', $html, $code);

    expect(trim($code[1] ?? ''))->toBe('ABCD-1234')
        ->and(DeviceAuthorization::query()->sole()->user_code)->toBe('ABCD1234');
});

test('the link that opens the authentication page has the code filled in', function () {
    $this->actingAs(User::factory()->create());

    $html = pairingPage()->html();
    preg_match('~<a[^>]*data-test="open-authentication-page"[^>]*>~s', $html, $link);

    expect($link[0] ?? '')->toContain('href="https://issuer.configured.test/oauth2/device?user_code=ABCD-1234"');
});

test('the link opens the plain authentication page when the provider gives no address with the code filled in', function () {
    $this->actingAs(User::factory()->create());
    Http::preventStrayRequests();
    Http::fake(['issuer.configured.test/oauth2/device/code' => Http::response(AnicaFixtures::deviceCode(['verification_uri_complete' => null]))]);

    $html = Livewire::test('pages::connections.index')->call('startPairing', 'anica')->html();
    preg_match('~<a[^>]*data-test="open-authentication-page"[^>]*>~s', $html, $link);

    expect($link[0] ?? '')->toContain('href="https://issuer.configured.test/oauth2/device"')
        ->not->toContain('user_code');
});

test('shows why a pairing could not start, closing the modal so the reason is seen, and keeps the add button available', function () {
    $this->actingAs(User::factory()->create());
    Http::preventStrayRequests();
    Http::fake(['issuer.configured.test/oauth2/device/code' => Http::response(['error' => 'invalid_scope'], 400)]);

    Livewire::test('pages::connections.index')
        ->call('startPairing', 'anica')
        ->assertSee('Anica refused the device authorization request (invalid_scope).')
        ->assertSeeHtml('data-test="pairing-error"')
        ->assertSeeHtml('data-test="add-account"')
        ->assertDispatched('modal-close', name: 'add-account')
        ->assertDontSee('Approve the connection in');
    expect(DeviceAuthorization::query()->count())->toBe(0);
});

test('refuses a provider that cannot be added without contacting anyone', function (string $provider) {
    $this->actingAs(User::factory()->create());
    Http::preventStrayRequests();

    Livewire::test('pages::connections.index')
        ->call('startPairing', $provider)
        ->assertSee('That provider cannot be added.')
        ->assertDispatched('modal-close', name: 'add-account');
    Http::assertNothingSent();
    expect(DeviceAuthorization::query()->count())->toBe(0);
})->with([
    'a provider that does not exist' => ['nonexistent'],
]);

/**
 * Fake Anica, with the token and profile endpoints giving the answers a poll will get.
 */
function fakeAnica(mixed $tokenResponse = null, mixed $profileResponse = null): void
{
    Http::preventStrayRequests();
    Http::fake([
        'issuer.configured.test/oauth2/device/code' => Http::response(AnicaFixtures::deviceCode()),
        'issuer.configured.test/oauth2/token' => $tokenResponse ?? Http::response(['error' => 'authorization_pending'], 400),
        'api.configured.test/v9/me' => $profileResponse ?? Http::response(['data' => ['id' => 4821, 'username' => 'akira']]),
    ]);
}

/**
 * Fake Anica, then start adding an account from the page.
 */
function pairingPage(mixed $tokenResponse = null, mixed $profileResponse = null): Testable
{
    fakeAnica($tokenResponse, $profileResponse);

    return Livewire::test('pages::connections.index')->call('startPairing', 'anica');
}

test('the pending panel polls at the session interval', function () {
    $this->actingAs(User::factory()->create());

    pairingPage()->assertSeeHtml('wire:poll.5s="pollPairing"');
});

test('a poll before the interval has passed does not contact the provider', function () {
    $this->freezeSecond();
    $this->actingAs(User::factory()->create());
    $page = pairingPage();

    $page->call('pollPairing')->assertSee('ABCD-1234');

    Http::assertSentCount(1);
});

test('a slow-down makes the panel poll less often', function () {
    $this->freezeSecond();
    $this->actingAs(User::factory()->create());
    $page = pairingPage(Http::response(['error' => 'slow_down'], 400));
    $this->travel(5)->seconds();

    $page->call('pollPairing')
        ->assertSee('ABCD-1234')
        ->assertSeeHtml('wire:poll.10s="pollPairing"')
        ->assertDontSeeHtml('wire:poll.5s="pollPairing"');
});

test('shows a denial and offers to add the account again', function () {
    $this->freezeSecond();
    $this->actingAs(User::factory()->create());
    $page = pairingPage(Http::response(['error' => 'access_denied'], 401));
    $this->travel(5)->seconds();

    $page->call('pollPairing')
        ->assertSee('The connection was denied in Anica. Add the account again to get a new code.')
        ->assertSeeHtml('data-test="add-account"')
        ->assertDispatched('modal-close', name: 'add-account')
        ->assertDontSee('ABCD-1234');
});

test('shows an expired code and offers to add the account again', function (string $error) {
    $this->freezeSecond();
    $this->actingAs(User::factory()->create());
    $page = pairingPage(Http::response(['error' => $error], 400));
    $this->travel(5)->seconds();

    $page->call('pollPairing')
        ->assertSee('The code expired before it was approved. Add the account again to get a new code.')
        ->assertSeeHtml('data-test="add-account"')
        ->assertDispatched('modal-close', name: 'add-account')
        ->assertDontSee('ABCD-1234');
})->with(['expired_token', 'invalid_grant']);

test('reports a problem reaching the provider without losing the code', function () {
    $this->freezeSecond();
    $this->actingAs(User::factory()->create());
    $page = pairingPage(Http::failedConnection());
    $this->travel(5)->seconds();

    $page->call('pollPairing')
        ->assertSee('Anica could not be reached.')
        ->assertSee('ABCD-1234');
});

test('cancelling discards the session and closes the modal', function () {
    $this->actingAs(User::factory()->create());
    $page = pairingPage();

    $page->call('cancelPairing')
        ->assertSeeHtml('data-test="add-account"')
        ->assertDispatched('modal-close', name: 'add-account')
        ->assertSeeHtml('data-test="provider-choices"')
        ->assertDontSee('ABCD-1234');
    expect(DeviceAuthorization::query()->count())->toBe(0);
});

test('closing the modal while a pairing is pending discards it', function () {
    $this->actingAs(User::factory()->create());
    $page = pairingPage();

    $page->call('dismissPairing')->assertDontSee('ABCD-1234');
    $page->call('pollPairing');

    expect(DeviceAuthorization::query()->count())->toBe(0);
    Http::assertSentCount(1);
});

test('closing the modal after a pairing has ended leaves the reason on the page and contacts no one', function () {
    $this->freezeSecond();
    $this->actingAs(User::factory()->create());
    $page = pairingPage(Http::response(['error' => 'access_denied'], 401));
    $this->travel(5)->seconds();
    $page->call('pollPairing');

    $page->call('dismissPairing')
        ->assertSee('The connection was denied in Anica. Add the account again to get a new code.');
    Http::assertSentCount(2);
});

test('closing the modal when nothing is pending changes nothing', function () {
    $this->actingAs(User::factory()->create());
    Http::preventStrayRequests();

    Livewire::test('pages::connections.index')
        ->call('dismissPairing')
        ->assertHasNoErrors()
        ->assertNotDispatched('modal-close');
    Http::assertNothingSent();
});

test('an approval connects the account and lists it', function () {
    $this->freezeSecond();
    $this->actingAs(User::factory()->create());
    $page = pairingPage(Http::response(AnicaFixtures::tokens()));
    $this->travel(5)->seconds();

    $page->call('pollPairing')
        ->assertSee('Connected the Anica account akira.')
        ->assertSeeHtml('alt="Anica"')
        ->assertSee('akira')
        ->assertSee('Connected')
        ->assertSeeHtml('data-test="add-account"')
        ->assertDispatched('modal-close', name: 'add-account')
        ->assertDontSee('ABCD-1234')
        ->assertDontSee('No accounts are connected yet.');
    expect(Connection::query()->sole()->username)->toBe('akira');
});

test('an approval that cannot be completed says why and offers to add the account again', function () {
    $this->freezeSecond();
    $this->actingAs(User::factory()->create());
    $page = pairingPage(Http::response(AnicaFixtures::tokens()), Http::response([], 500));
    $this->travel(5)->seconds();

    $page->call('pollPairing')
        ->assertSee('The approval could not be completed: Anica responded with HTTP 500. Add the account again to get a new code.')
        ->assertSeeHtml('data-test="add-account"')
        ->assertDispatched('modal-close', name: 'add-account')
        ->assertDontSee('ABCD-1234');
    expect(Connection::query()->count())->toBe(0);
});

test('lists existing connections with their provider, username and status', function () {
    $this->actingAs(User::factory()->create());
    Connection::factory()->create(['provider' => 'anica', 'username' => 'akira']);
    Connection::factory()->reauthorizationRequired()->create(['provider' => 'anica', 'username' => 'mika']);

    Livewire::test('pages::connections.index')
        ->assertSeeHtml('alt="Anica"')
        ->assertSee('akira')
        ->assertSee('mika')
        ->assertDontSee('Anica · akira')
        ->assertSee('Reauthorization required');
});

test('reconnecting asks for the connection\'s own account and keeps its history', function () {
    $this->freezeSecond();
    $this->actingAs(User::factory()->create());
    $connection = Connection::factory()->reauthorizationRequired()->create([
        'provider' => 'anica',
        'provider_user_id' => '4821',
        'username' => 'akira',
    ]);
    fakeAnica(Http::response(AnicaFixtures::tokens()));
    $page = Livewire::test('pages::connections.index')
        ->assertSeeHtml('data-test="reconnect-'.$connection->uuid.'"')
        ->call('startReconnect', $connection->uuid);

    $page->assertDispatched('modal-show', name: 'add-account')
        ->assertSee('Reconnect akira in Anica')
        ->assertSee('Sign in to the account akira')
        ->assertSee('ABCD-1234')
        ->assertSeeHtml('data-test="reconnect-'.$connection->uuid.'"');
    $this->travel(5)->seconds();

    $page->call('pollPairing')
        ->assertSee('Reconnected the Anica account akira.')
        ->assertSeeHtml('data-test="reconnect-'.$connection->uuid.'"');
    expect($connection->fresh()->status->value)->toBe('connected')
        ->and(Connection::query()->count())->toBe(1);
});

test('an approval for another account is refused and says how to try again', function () {
    $this->freezeSecond();
    $this->actingAs(User::factory()->create());
    $connection = Connection::factory()->reauthorizationRequired()->create([
        'provider' => 'anica',
        'provider_user_id' => '9999',
        'username' => 'someone',
    ]);
    fakeAnica(Http::response(AnicaFixtures::tokens()));
    $page = Livewire::test('pages::connections.index')->call('startReconnect', $connection->uuid);
    $this->travel(5)->seconds();

    $page->call('pollPairing')
        ->assertSee('The approval was for a different account (akira) than the one being reconnected (someone). Reconnect the account again to get a new code.')
        ->assertDontSee('ABCD-1234');
    expect($connection->fresh()->credential)->toBeNull()
        ->and($connection->fresh()->status->value)->toBe('reauthorization_required');
});

test('reconnecting a connection that no longer exists reports it without contacting the provider', function () {
    $this->actingAs(User::factory()->create());
    Http::preventStrayRequests();

    Livewire::test('pages::connections.index')
        ->call('startReconnect', '00000000-0000-0000-0000-000000000000')
        ->assertSee('That connection no longer exists.')
        ->assertNotDispatched('modal-show');
    Http::assertNothingSent();
});

test('disconnecting asks for confirmation in a modal and changes nothing until it is confirmed', function () {
    $this->actingAs(User::factory()->create());
    $connection = Connection::factory()->create(['username' => 'akira', 'display_name' => 'Main account']);
    Credential::factory()->for($connection)->create();

    Livewire::test('pages::connections.index')
        ->assertDontSeeHtml('wire:confirm=')
        ->call('confirmDisconnect', $connection->uuid)
        ->assertSet('disconnectingConnection', $connection->uuid)
        ->assertDispatched('modal-show')
        ->assertSee('Disconnect this account?')
        ->assertSee('Main account')
        ->assertSeeHtml('data-test="confirm-disconnect"')
        ->assertDontSee('Disconnected the Anica account');

    expect($connection->fresh()->isConnected())->toBeTrue()
        ->and($connection->fresh()->credential)->not->toBeNull();
});

test('confirming the modal disconnects the account and closes it', function () {
    $this->actingAs(User::factory()->create());
    $connection = Connection::factory()->create(['provider' => 'anica', 'username' => 'akira']);
    Credential::factory()->for($connection)->create();

    Livewire::test('pages::connections.index')
        ->call('confirmDisconnect', $connection->uuid)
        ->call('disconnect', $connection->uuid)
        ->assertDispatched('modal-close')
        ->assertSee('Disconnected the Anica account akira. Its backups were kept.');

    expect($connection->fresh()->isConnected())->toBeFalse()
        ->and($connection->fresh()->credential)->toBeNull();
});

test('asking to disconnect a connection that no longer exists reports it without opening the modal', function () {
    $this->actingAs(User::factory()->create());

    Livewire::test('pages::connections.index')
        ->call('confirmDisconnect', '00000000-0000-0000-0000-000000000000')
        ->assertSee('That connection no longer exists.')
        ->assertNotDispatched('modal-show');
});

test('disconnecting from the page deletes the credentials, keeps the backups and offers to reconnect', function () {
    $this->actingAs(User::factory()->create());
    Http::preventStrayRequests();
    $connection = Connection::factory()->create(['provider' => 'anica', 'username' => 'akira']);
    Credential::factory()->for($connection)->create();
    $snapshot = Snapshot::factory()->for($connection)->create();

    Livewire::test('pages::connections.index')
        ->call('disconnect', $connection->uuid)
        ->assertSee('Disconnected the Anica account akira. Its backups were kept.')
        ->assertSee('Disconnected')
        ->assertSeeHtml('data-test="reconnect-'.$connection->uuid.'"')
        ->assertDontSeeHtml('data-test="disconnect-'.$connection->uuid.'"');
    $this->assertModelExists($snapshot);
    expect($connection->fresh()->credential)->toBeNull();
    Http::assertNothingSent();
});

test('disconnecting a connection that no longer exists reports it', function () {
    $this->actingAs(User::factory()->create());

    Livewire::test('pages::connections.index')
        ->call('disconnect', '00000000-0000-0000-0000-000000000000')
        ->assertSee('That connection no longer exists.');
});

test('explains on the connections screen that Anica backups reflect the mature-content setting', function () {
    $this->actingAs(User::factory()->create());
    Connection::factory()->create(['provider' => 'anica']);

    Livewire::test('pages::connections.index')
        ->assertSee('About Anica backups')
        ->assertSee('Backups reflect the account\'s mature-content setting on Anica.')
        ->assertSee('they are missing from the next backup and can appear as removed in the comparison')
        ->assertSeeHtml('data-test="provider-note"');
});

test('shows no note about MyAnimeList or AniList backups, since only Anica has a caveat to explain', function () {
    $this->actingAs(User::factory()->create());
    Connection::factory()->create(['provider' => 'mal']);
    Connection::factory()->create(['provider' => 'anilist']);

    Livewire::test('pages::connections.index')
        ->assertDontSee('About MyAnimeList backups')
        ->assertDontSee('About AniList backups')
        ->assertDontSeeHtml('data-test="provider-note"');
});

test('keeps the mature-content explanation away while the first Anica account is being paired', function () {
    $this->actingAs(User::factory()->create());

    pairingPage()->assertDontSee('About Anica backups');
});

test('keeps the mature-content explanation away until an Anica account exists', function () {
    $this->actingAs(User::factory()->create());

    Livewire::test('pages::connections.index')->assertDontSee('About Anica backups');
});
