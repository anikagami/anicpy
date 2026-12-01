<?php

use App\Enums\ConnectionStatus;
use App\Integrations\Pairing\ConnectionReauthorizer;
use App\Models\Connection;
use App\Models\Credential;

test('flags every connected account of the provider and discards its refresh token', function () {
    $accounts = Connection::factory()->count(2)->create(['provider' => 'mal']);
    $accounts->each(fn (Connection $account) => Credential::factory()->for($account)->create());

    $flagged = app(ConnectionReauthorizer::class)->requireReauthorization('mal');

    expect($flagged)->toBe(2);
    $accounts->each(function (Connection $account) {
        expect($account->fresh()->status)->toBe(ConnectionStatus::ReauthorizationRequired)
            ->and($account->credential()->sole()->refresh_token)->toBeNull();
    });
});

test('leaves accounts of other providers, disconnected accounts and flagged accounts as they were', function () {
    $otherProvider = Connection::factory()->create(['provider' => 'anilist']);
    $otherCredential = Credential::factory()->for($otherProvider)->create();
    $disconnected = Connection::factory()->disconnected()->create(['provider' => 'mal']);
    $alreadyFlagged = Connection::factory()->reauthorizationRequired()->create(['provider' => 'mal']);

    $flagged = app(ConnectionReauthorizer::class)->requireReauthorization('mal');

    expect($flagged)->toBe(0)
        ->and($otherProvider->fresh()->status)->toBe(ConnectionStatus::Connected)
        ->and($otherCredential->fresh()->refresh_token)->toBe($otherCredential->refresh_token)
        ->and($disconnected->fresh()->status)->toBe(ConnectionStatus::Disconnected)
        ->and($alreadyFlagged->fresh()->status)->toBe(ConnectionStatus::ReauthorizationRequired);
});

test('lists only the connected accounts of the provider, by username', function () {
    Connection::factory()->create(['provider' => 'mal', 'username' => 'zed']);
    Connection::factory()->create(['provider' => 'mal', 'username' => 'amy']);
    Connection::factory()->disconnected()->create(['provider' => 'mal', 'username' => 'bob']);
    Connection::factory()->create(['provider' => 'anilist', 'username' => 'cat']);

    $accounts = app(ConnectionReauthorizer::class)->connectedAccounts('mal');

    expect($accounts->pluck('username')->all())->toBe(['amy', 'zed']);
});
