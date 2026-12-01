<?php

use App\Events\ConnectionPaired;
use App\Models\Connection;
use App\Models\Credential;
use App\Models\DeviceAuthorization;
use App\Models\ProviderConfiguration;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Support\AniListFixtures;
use Tests\Support\MyAnimeListFixtures;

beforeEach(function () {
    ProviderConfiguration::factory()->oauthApp()->create();
});

/**
 * Get the session of an administrator who started pairing a MyAnimeList account and has not come back yet.
 *
 * @return array<string, array<string, mixed>>
 */
function pendingMyAnimeListPairing(string $state, ?int $reconnecting = null): array
{
    return ["oauth.pending.{$state}" => ['provider' => 'mal', 'code_verifier' => 'verifier-from-session', 'connection' => $reconnecting, 'started_at' => now()->getTimestamp()]];
}

/**
 * Fake MyAnimeList, with the token endpoint and the profile giving the answers an approval gets.
 */
function fakeMyAnimeList(): void
{
    Http::preventStrayRequests();
    Http::fake([
        'myanimelist.net/v1/oauth2/token' => Http::response(MyAnimeListFixtures::tokens()),
        'api.myanimelist.net/v2/users/@me' => Http::response(MyAnimeListFixtures::profile()),
    ]);
}

test('the callback is only for a signed-in administrator', function () {
    Http::preventStrayRequests();

    $this->get(route('oauth.callback', ['provider' => 'mal', 'state' => str_repeat('a', 40), 'code' => 'code-1']))
        ->assertRedirect(route('login'));
    Http::assertNothingSent();
});

test('coming back from MyAnimeList connects the account and reports it on the connections page', function () {
    Event::fake([ConnectionPaired::class]);
    fakeMyAnimeList();
    $state = str_repeat('s', 40);

    $this->actingAs(User::factory()->create())
        ->withSession(pendingMyAnimeListPairing($state))
        ->get(route('oauth.callback', ['provider' => 'mal', 'state' => $state, 'code' => 'code-1']))
        ->assertRedirect(route('connections.index'))
        ->assertSessionHas('pairingNotice', 'Connected the MyAnimeList account akira.');

    $connection = Connection::query()->sole();
    expect($connection->provider)->toBe('mal')
        ->and($connection->provider_user_id)->toBe('4242')
        ->and(Credential::query()->sole()->token)->toBe('access-token-1');
    Http::assertSent(fn (Request $request) => $request->url() === 'https://myanimelist.net/v1/oauth2/token'
        && $request['code'] === 'code-1'
        && $request['code_verifier'] === 'verifier-from-session'
        && $request['redirect_uri'] === 'https://anicpy.test/oauth/mal/callback');
    Event::assertDispatched(ConnectionPaired::class, fn (ConnectionPaired $event) => $event->connection->is($connection));
});

test('coming back to reconnect an account reports it as reconnected', function () {
    Event::fake([ConnectionPaired::class]);
    fakeMyAnimeList();
    $connection = Connection::factory()->reauthorizationRequired()->create(['provider' => 'mal', 'provider_user_id' => '4242', 'username' => 'akira']);
    $state = str_repeat('s', 40);

    $this->actingAs(User::factory()->create())
        ->withSession(pendingMyAnimeListPairing($state, $connection->id))
        ->get(route('oauth.callback', ['provider' => 'mal', 'state' => $state, 'code' => 'code-1']))
        ->assertRedirect(route('connections.index'))
        ->assertSessionHas('pairingNotice', 'Reconnected the MyAnimeList account akira.');

    expect(Connection::query()->count())->toBe(1);
});

test('denying the request on MyAnimeList is reported on the connections page without contacting it', function () {
    Http::preventStrayRequests();
    $state = str_repeat('s', 40);

    $this->actingAs(User::factory()->create())
        ->withSession(pendingMyAnimeListPairing($state))
        ->get(route('oauth.callback', ['provider' => 'mal', 'state' => $state, 'error' => 'access_denied']))
        ->assertRedirect(route('connections.index'))
        ->assertSessionHas('pairingError', 'The connection was denied in MyAnimeList. Add the account again.');
    Http::assertNothingSent();
    expect(Connection::query()->count())->toBe(0);
});

test('a return that this session did not start is refused without contacting MyAnimeList', function () {
    Http::preventStrayRequests();

    $this->actingAs(User::factory()->create())
        ->get(route('oauth.callback', ['provider' => 'mal', 'state' => str_repeat('x', 40), 'code' => 'code-1']))
        ->assertRedirect(route('connections.index'))
        ->assertSessionHas('pairingError', 'This authorization is not valid any more. Add the account again.');
    Http::assertNothingSent();
    expect(Connection::query()->count())->toBe(0);
});

test('parameters sent as lists are treated as missing instead of failing the request', function () {
    Http::preventStrayRequests();

    $this->actingAs(User::factory()->create())
        ->get(route('oauth.callback', ['provider' => 'mal']).'?state[]=a&code[]=b&error[]=c')
        ->assertRedirect(route('connections.index'))
        ->assertSessionHas('pairingError', 'This authorization is not valid any more. Add the account again.');
});

test('the connections page shows what the callback left for it', function (string $key, string $marker) {
    $this->actingAs(User::factory()->create())
        ->withSession([$key => 'Something to read.'])
        ->get(route('connections.index'))
        ->assertOk()
        ->assertSeeHtml($marker)
        ->assertSee('Something to read.');
})->with([
    'a failure' => ['pairingError', 'data-test="pairing-error"'],
    'a success' => ['pairingNotice', 'data-test="pairing-notice"'],
]);

test('choosing MyAnimeList sends the administrator to its authorization page and remembers the pairing', function () {
    $this->actingAs(User::factory()->create());
    Http::preventStrayRequests();

    $page = Livewire::test('pages::connections.index')
        ->call('startPairing', 'mal')
        ->assertHasNoErrors()
        ->assertRedirectContains('https://myanimelist.net/v1/oauth2/authorize?');

    parse_str((string) parse_url($page->effects['redirect'], PHP_URL_QUERY), $query);
    Http::assertNothingSent();
    expect($query['state'])->toMatch('/^[A-Za-z0-9]{40}$/')
        ->and($query['code_challenge'])->toBe(session("oauth.pending.{$query['state']}.code_verifier"))
        ->and(session("oauth.pending.{$query['state']}.provider"))->toBe('mal')
        ->and(session("oauth.pending.{$query['state']}.connection"))->toBeNull()
        ->and(DeviceAuthorization::query()->count())->toBe(0);
});

test('reconnecting a MyAnimeList account sends the administrator back to authorize it and remembers which account', function () {
    $this->actingAs(User::factory()->create());
    $connection = Connection::factory()->reauthorizationRequired()->create(['provider' => 'mal']);
    Http::preventStrayRequests();

    $page = Livewire::test('pages::connections.index')
        ->call('startReconnect', $connection->uuid)
        ->assertRedirectContains('https://myanimelist.net/v1/oauth2/authorize?');

    parse_str((string) parse_url($page->effects['redirect'], PHP_URL_QUERY), $query);
    expect(session("oauth.pending.{$query['state']}.connection"))->toBe($connection->id);
});

test('the connections page offers to finish a pairing that was started and not come back from, and says which', function () {
    $state = str_repeat('s', 40);
    $connection = Connection::factory()->reauthorizationRequired()->create(['provider' => 'mal', 'username' => 'akira']);

    $this->actingAs(User::factory()->create())->withSession(pendingMyAnimeListPairing($state));
    $adding = Livewire::test('pages::connections.index');
    $this->withSession(pendingMyAnimeListPairing($state, $connection->id));
    $reconnecting = Livewire::test('pages::connections.index');

    $adding->assertSeeHtml('data-test="awaited-pairing"')
        ->assertSee('You started connecting your MyAnimeList account but have not come back.');
    $reconnecting->assertSee('You started reconnecting akira in MyAnimeList but have not come back.');
});

test('the connections page offers nothing to finish when no pairing was started or the one that was has gone stale', function () {
    $this->freezeSecond();
    $state = str_repeat('s', 40);
    $this->actingAs(User::factory()->create());

    Livewire::test('pages::connections.index')->assertDontSeeHtml('data-test="awaited-pairing"');

    $this->withSession(pendingMyAnimeListPairing($state));
    $this->travel(16)->minutes();

    Livewire::test('pages::connections.index')->assertDontSeeHtml('data-test="awaited-pairing"');
});

test('pasting the address the browser was left on connects the account, whatever host it is, and uses the saved redirect address', function () {
    Event::fake([ConnectionPaired::class]);
    fakeMyAnimeList();
    $state = str_repeat('s', 40);
    $this->actingAs(User::factory()->create())->withSession(pendingMyAnimeListPairing($state));

    Livewire::test('pages::connections.index')
        ->set('redirectLink', "http://localhost:9/oauth/mal/callback?code=code-1&state={$state}")
        ->call('finishWithLink')
        ->assertHasNoErrors()
        ->assertSet('pairingNotice', 'Connected the MyAnimeList account akira.')
        ->assertSet('pairingError', null)
        ->assertSet('redirectLink', '')
        ->assertDontSeeHtml('data-test="awaited-pairing"')
        ->assertSee('akira');

    $connection = Connection::query()->sole();
    expect($connection->provider)->toBe('mal')
        ->and(Credential::query()->sole()->token)->toBe('access-token-1');
    Http::assertSent(fn (Request $request) => $request->url() === 'https://myanimelist.net/v1/oauth2/token'
        && $request['code'] === 'code-1'
        && $request['code_verifier'] === 'verifier-from-session'
        && $request['redirect_uri'] === 'https://anicpy.test/oauth/mal/callback');
    Event::assertDispatched(ConnectionPaired::class, fn (ConnectionPaired $event) => $event->connection->is($connection));
});

test('pasting the address finishes a reconnect as reconnected', function () {
    Event::fake([ConnectionPaired::class]);
    fakeMyAnimeList();
    $connection = Connection::factory()->reauthorizationRequired()->create(['provider' => 'mal', 'provider_user_id' => '4242', 'username' => 'akira']);
    $state = str_repeat('s', 40);
    $this->actingAs(User::factory()->create())->withSession(pendingMyAnimeListPairing($state, $connection->id));

    Livewire::test('pages::connections.index')
        ->set('redirectLink', "http://localhost:9/?code=code-1&state={$state}")
        ->call('finishWithLink')
        ->assertSet('pairingNotice', 'Reconnected the MyAnimeList account akira.');

    expect(Connection::query()->count())->toBe(1);
});

test('pasting the address works the same for AniList', function () {
    Event::fake([ConnectionPaired::class]);
    ProviderConfiguration::factory()->oauthApp('anilist')->create();
    Http::preventStrayRequests();
    Http::fake([
        'anilist.co/api/v2/oauth/token' => Http::response(AniListFixtures::tokens()),
        'graphql.anilist.co' => Http::response(AniListFixtures::viewer()),
    ]);
    $state = str_repeat('s', 40);
    $this->actingAs(User::factory()->create())
        ->withSession(["oauth.pending.{$state}" => ['provider' => 'anilist', 'code_verifier' => 'unused', 'connection' => null, 'started_at' => now()->getTimestamp()]]);

    Livewire::test('pages::connections.index')
        ->assertSee('You started connecting your AniList account but have not come back.')
        ->set('redirectLink', "http://localhost:9/?code=code-1&state={$state}")
        ->call('finishWithLink')
        ->assertSet('pairingNotice', 'Connected the AniList account akira.');

    expect(Connection::query()->sole()->provider)->toBe('anilist');
    Http::assertSent(fn (Request $request) => $request->url() === 'https://anilist.co/api/v2/oauth/token' && $request['code'] === 'code-1');
});

test('pasting a refusal reports it without contacting MyAnimeList', function () {
    Http::preventStrayRequests();
    $state = str_repeat('s', 40);
    $this->actingAs(User::factory()->create())->withSession(pendingMyAnimeListPairing($state));

    Livewire::test('pages::connections.index')
        ->set('redirectLink', "http://localhost:9/?error=access_denied&state={$state}")
        ->call('finishWithLink')
        ->assertSet('pairingError', 'The connection was denied in MyAnimeList. Add the account again.')
        ->assertSet('pairingNotice', null)
        ->assertDontSeeHtml('data-test="awaited-pairing"');

    Http::assertNothingSent();
    expect(Connection::query()->count())->toBe(0);
});

test('pasting a state this session did not issue is refused without contacting MyAnimeList', function () {
    Http::preventStrayRequests();
    $this->actingAs(User::factory()->create())->withSession(pendingMyAnimeListPairing(str_repeat('s', 40)));

    Livewire::test('pages::connections.index')
        ->set('redirectLink', 'http://localhost:9/?code=code-1&state='.str_repeat('x', 40))
        ->call('finishWithLink')
        ->assertSet('pairingError', 'This authorization is not valid any more. Add the account again.');

    Http::assertNothingSent();
    expect(Connection::query()->count())->toBe(0);
});

test('pasting something that is not the address of a return asks again and keeps waiting', function (string $text) {
    Http::preventStrayRequests();
    $this->actingAs(User::factory()->create())->withSession(pendingMyAnimeListPairing(str_repeat('s', 40)));

    Livewire::test('pages::connections.index')
        ->set('redirectLink', $text)
        ->call('finishWithLink')
        ->assertHasErrors(['redirectLink'])
        ->assertSee('That is not the address the provider sent you back to.')
        ->assertSeeHtml('data-test="awaited-pairing"');

    Http::assertNothingSent();
    expect(Connection::query()->count())->toBe(0);
})->with([
    'an empty field' => [''],
    'text that is not an address' => ['I approved it'],
    'the authorization page, which has a state but no code' => ['https://myanimelist.net/v1/oauth2/authorize?response_type=code&state='.str_repeat('s', 40)],
]);

test('cancelling stops waiting and refuses a late return', function () {
    Http::preventStrayRequests();
    $state = str_repeat('s', 40);
    $this->actingAs(User::factory()->create())->withSession(pendingMyAnimeListPairing($state));

    Livewire::test('pages::connections.index')
        ->call('abandonAwaitedPairing')
        ->assertDontSeeHtml('data-test="awaited-pairing"');

    $this->get(route('oauth.callback', ['provider' => 'mal', 'state' => $state, 'code' => 'code-1']))
        ->assertSessionHas('pairingError', 'This authorization is not valid any more. Add the account again.');
    Http::assertNothingSent();
});

test('the connections page covers itself while it hands the administrator to the provider', function (string $provider, string $name) {
    ProviderConfiguration::factory()->oauthApp('anilist')->create();
    $this->actingAs(User::factory()->create());
    Http::preventStrayRequests();

    Livewire::test('pages::connections.index')
        ->assertSeeHtml('data-test="leaving-overlay"')
        ->call('startPairing', $provider)
        ->assertDispatched('leaving-for-provider', message: "Taking you to {$name}…");
})->with([
    'MyAnimeList' => ['mal', 'MyAnimeList'],
    'AniList' => ['anilist', 'AniList'],
]);

test('reconnecting an account covers the page while it hands the administrator to the provider', function () {
    $this->actingAs(User::factory()->create());
    $connection = Connection::factory()->reauthorizationRequired()->create(['provider' => 'mal']);
    Http::preventStrayRequests();

    Livewire::test('pages::connections.index')
        ->call('startReconnect', $connection->uuid)
        ->assertDispatched('leaving-for-provider', message: 'Taking you to MyAnimeList…');
});
