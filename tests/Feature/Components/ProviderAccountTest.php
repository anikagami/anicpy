<?php

use App\Models\Connection;

test('shows the provider\'s logo with the username instead of writing the provider out', function () {
    $connection = Connection::factory()->make(['provider' => 'anica', 'username' => 'akira']);

    $this->blade('<x-provider-account :connection="$connection" />', ['connection' => $connection])
        ->assertSeeHtml('src="'.asset('anica.png').'"')
        ->assertSeeHtml('alt="Anica"')
        ->assertSeeHtml('title="Anica"')
        ->assertSee('akira')
        ->assertDontSee('Anica ·');
});

test('shows the given name in place of the username', function () {
    $connection = Connection::factory()->make(['provider' => 'anica', 'username' => 'akira']);

    $this->blade('<x-provider-account :connection="$connection" name="Main account" />', ['connection' => $connection])
        ->assertSeeHtml('alt="Anica"')
        ->assertSee('Main account')
        ->assertDontSee('akira');
});

test('writes the provider out when it has no logo', function () {
    $connection = Connection::factory()->make(['provider' => 'retired', 'username' => 'akira']);

    $this->blade('<x-provider-account :connection="$connection" />', ['connection' => $connection])
        ->assertSee('retired · akira')
        ->assertDontSeeHtml('data-test="provider-logo"');
});
