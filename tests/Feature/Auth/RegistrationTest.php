<?php

use App\Models\User;
use Illuminate\Support\Facades\Hash;

test('the registration screen is available while no account exists', function () {
    $this->get('/register')
        ->assertOk()
        ->assertSee('Create the administrator account')
        ->assertSeeHtml('data-test="register-button"');
});

test('registering creates the administrator, signs them in and takes them to the dashboard', function () {
    $this->post('/register', [
        'name' => 'Anime Admin',
        'email' => 'Admin@Example.com',
        'password' => 'ALongPassword1',
        'password_confirmation' => 'ALongPassword1',
    ])->assertRedirect(route('dashboard', absolute: false));

    $administrator = User::query()->sole();

    expect($administrator->name)->toBe('Anime Admin')
        ->and($administrator->email)->toBe('admin@example.com')
        ->and(Hash::check('ALongPassword1', $administrator->password))->toBeTrue();
    $this->assertAuthenticatedAs($administrator);
});

test('registration closes as soon as the first account exists', function () {
    $details = [
        'name' => 'Anime Admin',
        'email' => 'admin@example.com',
        'password' => 'ALongPassword1',
        'password_confirmation' => 'ALongPassword1',
    ];

    $this->post('/register', $details)->assertRedirect();
    $this->post(route('logout'));
    $this->assertGuest();

    $this->get('/register')->assertNotFound();
    $this->post('/register', [...$details, 'name' => 'Second Admin', 'email' => 'second@example.com'])->assertNotFound();

    expect(User::query()->sole()->email)->toBe('admin@example.com');
});

test('refuses incomplete or mismatched details and creates nothing', function (array $details, string $field) {
    $this->post('/register', [
        'name' => 'Anime Admin',
        'email' => 'admin@example.com',
        'password' => 'ALongPassword1',
        'password_confirmation' => 'ALongPassword1',
        ...$details,
    ])->assertSessionHasErrors($field);

    $this->assertGuest();
    expect(User::query()->count())->toBe(0);
})->with([
    'no name' => [['name' => ''], 'name'],
    'an email address that is not one' => [['email' => 'not-an-email'], 'email'],
    'a password that is not confirmed' => [['password_confirmation' => 'something-else'], 'password'],
    'a password that is too short' => [['password' => 'Abcde1f', 'password_confirmation' => 'Abcde1f'], 'password'],
    'a password without an uppercase letter' => [['password' => 'alllowercase1', 'password_confirmation' => 'alllowercase1'], 'password'],
    'a password without a lowercase letter' => [['password' => 'ALLUPPERCASE1', 'password_confirmation' => 'ALLUPPERCASE1'], 'password'],
    'a password without a number' => [['password' => 'NoNumbersHere', 'password_confirmation' => 'NoNumbersHere'], 'password'],
]);

test('the registration screen is not available once an account exists', function () {
    User::factory()->create();

    $this->get('/register')->assertNotFound();
});

test('direct registration requests are blocked once an account exists', function () {
    User::factory()->create();

    $response = $this->post('/register', [
        'name' => 'John Doe',
        'email' => 'test@example.com',
        'password' => 'ALongPassword1',
        'password_confirmation' => 'ALongPassword1',
    ]);

    $response->assertNotFound();

    $this->assertGuest();
    expect(User::query()->count())->toBe(1);
});

test('an authenticated administrator cannot register another account', function () {
    $this->actingAs(User::factory()->create());

    $this->post('/register', [
        'name' => 'John Doe',
        'email' => 'test@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ])->assertNotFound();

    expect(User::query()->count())->toBe(1);
});

test('the login page links to registration only while no account exists', function () {
    $this->get(route('login'))
        ->assertOk()
        ->assertSeeHtml('data-test="register-link"')
        ->assertSee('Create the administrator account')
        ->assertSee(route('register'));

    User::factory()->create();

    $this->get(route('login'))
        ->assertOk()
        ->assertDontSeeHtml('data-test="register-link"')
        ->assertDontSee('Sign up')
        ->assertDontSee('/register');
});
