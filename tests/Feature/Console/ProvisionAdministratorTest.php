<?php

use App\Models\User;
use Illuminate\Support\Facades\Hash;

test('the administrator can be provisioned and then log in', function () {
    $this->artisan('admin:provision')
        ->expectsQuestion('Name', 'Anime Admin')
        ->expectsQuestion('Email address', 'Admin@Example.com')
        ->expectsQuestion('Password', 'ALongPassword1')
        ->expectsQuestion('Confirm password', 'ALongPassword1')
        ->assertSuccessful();

    $administrator = User::query()->sole();

    expect($administrator->name)->toBe('Anime Admin')
        ->and($administrator->email)->toBe('admin@example.com')
        ->and(Hash::check('ALongPassword1', $administrator->password))->toBeTrue();

    $this->post(route('login.store'), [
        'email' => 'Admin@Example.com',
        'password' => 'ALongPassword1',
    ])->assertRedirect(route('dashboard', absolute: false));

    $this->assertAuthenticatedAs($administrator);
});

test('the name and email can be passed as options', function () {
    $this->artisan('admin:provision --name="Option Admin" --email=option@example.com')
        ->expectsQuestion('Password', 'ALongPassword1')
        ->expectsQuestion('Confirm password', 'ALongPassword1')
        ->assertSuccessful();

    expect(User::query()->sole()->email)->toBe('option@example.com');
});

test('a second administrator is never provisioned', function () {
    $existing = User::factory()->create();

    $this->artisan('admin:provision --name="Second Admin" --email=second@example.com')
        ->expectsOutputToContain('An administrator already exists')
        ->assertFailed();

    expect(User::query()->sole()->is($existing))->toBeTrue();
});

test('invalid input is reported and nothing is created', function () {
    $this->artisan('admin:provision --name="Bad Admin" --email=not-an-email')
        ->expectsQuestion('Password', 'ALongPassword1')
        ->expectsQuestion('Confirm password', 'a-different-password')
        ->expectsOutputToContain('The email field must be a valid email address.')
        ->expectsOutputToContain('The password field confirmation does not match.')
        ->assertFailed();

    expect(User::query()->count())->toBe(0);
});
