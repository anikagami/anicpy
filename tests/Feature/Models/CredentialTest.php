<?php

use App\Integrations\Enums\AuthenticationType;
use App\Models\Connection;
use App\Models\Credential;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

test('tokens and metadata are encrypted at rest and readable through the model', function () {
    $credential = Credential::factory()->create([
        'token' => 'access-token-value',
        'refresh_token' => 'refresh-token-value',
        'metadata' => ['account' => 'secret-account-detail'],
    ]);

    $stored = DB::table('credentials')->where('id', $credential->id)->first();

    expect($stored->token)->not->toContain('access-token-value')
        ->and($stored->refresh_token)->not->toContain('refresh-token-value')
        ->and($stored->metadata)->not->toContain('secret-account-detail');

    $fresh = $credential->fresh();

    expect($fresh->token)->toBe('access-token-value')
        ->and($fresh->refresh_token)->toBe('refresh-token-value')
        ->and($fresh->metadata)->toBe(['account' => 'secret-account-detail']);
});

test('secrets never appear when a credential is serialized', function () {
    $credential = Credential::factory()->create(['metadata' => ['account' => 'detail']]);

    expect($credential->fresh()->toArray())->not->toHaveKeys(['token', 'refresh_token', 'metadata'])
        ->and($credential->fresh()->toJson())->not->toContain($credential->token);
});

test('a connection has at most one credential row', function () {
    $connection = Connection::factory()->create();
    Credential::factory()->for($connection)->create();

    expect(fn () => Credential::factory()->for($connection)->create())
        ->toThrow(UniqueConstraintViolationException::class)
        ->and($connection->credential)->toBeInstanceOf(Credential::class);
});

test('a personal access token needs no refresh token, expiry or scopes', function () {
    $credential = Credential::factory()->personalAccessToken()->create()->fresh();

    expect($credential->authentication_type)->toBe(AuthenticationType::PersonalAccessToken)
        ->and($credential->refresh_token)->toBeNull()
        ->and($credential->expires_at)->toBeNull()
        ->and($credential->scopes)->toBeNull();
});

test('credentials are removed with their connection', function () {
    $connection = Connection::factory()->create();
    Credential::factory()->for($connection)->create();

    $connection->delete();

    expect(Credential::query()->count())->toBe(0);
});

test('authentication types are stored under their documented identifiers', function (AuthenticationType $type, string $stored) {
    $credential = Credential::factory()->create(['authentication_type' => $type]);

    expect(DB::table('credentials')->where('id', $credential->id)->value('authentication_type'))->toBe($stored)
        ->and($credential->fresh()->authentication_type)->toBe($type);
})->with([
    'device oauth' => [AuthenticationType::DeviceOAuth, 'device_oauth'],
    'authorization code' => [AuthenticationType::AuthorizationCode, 'authorization_code'],
    'personal access token' => [AuthenticationType::PersonalAccessToken, 'pat'],
]);
