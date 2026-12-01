<?php

use App\Models\User;
use Illuminate\Support\Facades\Hash;

test('sets a new password for the only account, which can then log in with it and no longer with the old one', function () {
    $administrator = User::factory()->create();

    $this->artisan('password:reset')
        ->expectsOutputToContain($administrator->email)
        ->expectsQuestion('New password', 'ANewLongPassword1')
        ->expectsQuestion('Confirm new password', 'ANewLongPassword1')
        ->assertSuccessful();

    expect(Hash::check('ANewLongPassword1', $administrator->fresh()->password))->toBeTrue();

    $this->post(route('login.store'), ['email' => $administrator->email, 'password' => 'password']);
    $this->assertGuest();

    $this->post(route('login.store'), ['email' => $administrator->email, 'password' => 'ANewLongPassword1'])
        ->assertRedirect(route('dashboard', absolute: false));
    $this->assertAuthenticatedAs($administrator);
});

test('signs out a browser that was told to remember the login', function () {
    $administrator = User::factory()->create(['remember_token' => 'remembered-under-the-old-password']);

    $this->artisan('password:reset')
        ->expectsQuestion('New password', 'ANewLongPassword1')
        ->expectsQuestion('Confirm new password', 'ANewLongPassword1')
        ->assertSuccessful();

    expect($administrator->fresh()->remember_token)->not->toBe('remembered-under-the-old-password');
});

test('resets the account named by its email address, whatever the case, and leaves the others alone', function () {
    $other = User::factory()->create();
    $named = User::factory()->create(['email' => 'named@example.com']);

    $this->artisan('password:reset --email=Named@Example.com')
        ->expectsQuestion('New password', 'ANewLongPassword1')
        ->expectsQuestion('Confirm new password', 'ANewLongPassword1')
        ->assertSuccessful();

    expect(Hash::check('ANewLongPassword1', $named->fresh()->password))->toBeTrue()
        ->and(Hash::check('password', $other->fresh()->password))->toBeTrue();
});

test('asks which account when there is more than one and no email address was given', function () {
    User::factory()->create();
    $named = User::factory()->create(['email' => 'named@example.com']);

    $this->artisan('password:reset')
        ->expectsQuestion('Email address', 'named@example.com')
        ->expectsQuestion('New password', 'ANewLongPassword1')
        ->expectsQuestion('Confirm new password', 'ANewLongPassword1')
        ->assertSuccessful();

    expect(Hash::check('ANewLongPassword1', $named->fresh()->password))->toBeTrue();
});

test('says so and changes nothing when there is no account yet', function () {
    $this->artisan('password:reset')
        ->expectsOutputToContain('There is no account yet')
        ->assertFailed();

    expect(User::query()->count())->toBe(0);
});

test('refuses an email address that no account has, and changes nothing', function () {
    $administrator = User::factory()->create();

    $this->artisan('password:reset --email=nobody@example.com')
        ->expectsOutputToContain('No account has the email address [nobody@example.com]')
        ->assertFailed();

    expect(Hash::check('password', $administrator->fresh()->password))->toBeTrue();
});

test('reports an invalid password and keeps the old one', function (string $password, string $confirmation, string $message) {
    $administrator = User::factory()->create();

    $this->artisan('password:reset')
        ->expectsQuestion('New password', $password)
        ->expectsQuestion('Confirm new password', $confirmation)
        ->expectsOutputToContain($message)
        ->assertFailed();

    expect(Hash::check('password', $administrator->fresh()->password))->toBeTrue();
})->with([
    'a confirmation that differs' => ['ANewLongPassword1', 'a-different-password', 'The password field confirmation does not match.'],
    'a password that is too short' => ['short', 'short', 'The password field must be at least 8 characters.'],
]);
