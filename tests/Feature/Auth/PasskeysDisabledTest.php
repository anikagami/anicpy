<?php

use App\Models\User;

test('registers no passkey endpoint', function (string $method, string $uri) {
    $this->actingAs(User::factory()->create());

    $this->call($method, $uri)->assertNotFound();
})->with([
    'the sign-in options' => ['GET', '/passkeys/login/options'],
    'the sign-in' => ['POST', '/passkeys/login'],
    'the confirmation options' => ['GET', '/passkeys/confirm/options'],
    'the confirmation' => ['POST', '/passkeys/confirm'],
    'the registration options' => ['GET', '/user/passkeys/options'],
    'the registration' => ['POST', '/user/passkeys'],
    'the removal' => ['DELETE', '/user/passkeys/1'],
    'the well-known endpoints' => ['GET', '/.well-known/passkey-endpoints'],
]);

test('offers no passkey on the login page or the password confirmation page', function (string $routeName, bool $signedIn) {
    if ($signedIn) {
        $this->actingAs(User::factory()->create());
    }

    $page = $this->get(route($routeName))->assertOk();

    expect(strtolower($page->getContent()))->not->toContain('passkey');
})->with([
    'the login page' => ['login', false],
    'the password confirmation page' => ['password.confirm', true],
]);
