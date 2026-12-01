<?php

use App\Models\User;

test('has no page or request to reset a password from the browser', function (string $method, string $uri) {
    User::factory()->create();

    $this->call($method, $uri)->assertNotFound();
})->with([
    'the page to ask for a link' => ['GET', '/forgot-password'],
    'the request for a link' => ['POST', '/forgot-password'],
    'the page to choose a new password' => ['GET', '/reset-password/some-token'],
    'the request to choose a new password' => ['POST', '/reset-password'],
]);

test('the login page offers no way to reset a forgotten password', function () {
    User::factory()->create();

    $this->get(route('login'))
        ->assertOk()
        ->assertDontSee('Forgot your password?')
        ->assertDontSee('forgot-password', false);
});
