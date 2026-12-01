<?php

use App\Actions\Fortify\AdministratorAlreadyExistsException;
use App\Actions\Fortify\CreateNewUser;
use App\Models\User;

test('refuses to create an account once the administrator exists, even when the request got past the route', function () {
    $administrator = User::factory()->create();

    expect(fn () => app(CreateNewUser::class)->create([
        'name' => 'Second Admin',
        'email' => 'second@example.com',
        'password' => 'ALongPassword1',
        'password_confirmation' => 'ALongPassword1',
    ]))->toThrow(AdministratorAlreadyExistsException::class);

    expect(User::query()->sole()->is($administrator))->toBeTrue();
});
