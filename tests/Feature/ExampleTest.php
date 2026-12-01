<?php

use App\Models\User;

test('sends a visitor who is not signed in straight to the login page', function () {
    $this->get(route('home'))->assertRedirect(route('login'));
});

test('sends the signed-in administrator to the dashboard', function () {
    $this->actingAs(User::factory()->create());

    $this->get(route('home'))->assertRedirect(route('dashboard'));
});

test('shows no landing page of its own, only the login page that the address leads to', function () {
    $this->followingRedirects()
        ->get(route('home'))
        ->assertOk()
        ->assertSeeHtml('data-test="login-button"')
        ->assertDontSee('laravel.com/docs');
});
