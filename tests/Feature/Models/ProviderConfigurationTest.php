<?php

use App\Models\ProviderConfiguration;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApplicationKey;

test('an OAuth app with a secret is set up once it has a client ID, a readable secret and a callback address', function () {
    $configuration = ProviderConfiguration::factory()->oauthApp()->create();

    expect($configuration->hasStoredClientSecret())->toBeTrue()
        ->and($configuration->hasClientSecret())->toBeTrue()
        ->and($configuration->isClientConfigured())->toBeTrue();
});

test('a public OAuth app needs no secret to be set up', function () {
    $configuration = ProviderConfiguration::factory()->oauthApp()->withoutClientSecret()->create();

    expect($configuration->hasStoredClientSecret())->toBeFalse()
        ->and($configuration->hasClientSecret())->toBeFalse()
        ->and($configuration->isClientConfigured())->toBeTrue();
});

test('an OAuth app that lacks a client ID or a callback address is not set up', function (string $missing) {
    $configuration = ProviderConfiguration::factory()->oauthApp()->create([$missing => null]);

    expect($configuration->isClientConfigured())->toBeFalse();
})->with([
    'client ID' => ['client_id'],
    'callback address' => ['callback_url'],
]);

test('a secret that was encrypted with another application key counts as missing instead of failing, and the app is not set up', function () {
    ProviderConfiguration::factory()->oauthApp()->create();
    ApplicationKey::lose();

    $configuration = ProviderConfiguration::query()->where('provider', 'mal')->sole();

    expect($configuration->hasStoredClientSecret())->toBeTrue()
        ->and($configuration->hasClientSecret())->toBeFalse()
        ->and($configuration->isClientConfigured())->toBeFalse();
});

test('a provider has at most one shared configuration', function () {
    ProviderConfiguration::factory()->create(['provider' => 'example']);

    expect(fn () => ProviderConfiguration::factory()->create(['provider' => 'example']))
        ->toThrow(UniqueConstraintViolationException::class);
});

test('the client secret is encrypted at rest and hidden from serialization', function () {
    $configuration = ProviderConfiguration::factory()->create([
        'client_secret' => 'super-secret-value',
    ]);

    $stored = DB::table('provider_configurations')->where('id', $configuration->id)->value('client_secret');

    expect($stored)->not->toContain('super-secret-value')
        ->and($configuration->fresh()->client_secret)->toBe('super-secret-value')
        ->and($configuration->fresh()->toArray())->not->toHaveKey('client_secret');
});

test('a public client needs no secret or callback URL', function () {
    $configuration = ProviderConfiguration::factory()->create([
        'provider' => 'example',
        'client_id' => '1e74e468-586c-4634-af6a-5aaf2d85c825',
        'settings' => ['scope' => 'account:read'],
    ])->fresh();

    expect($configuration->client_secret)->toBeNull()
        ->and($configuration->callback_url)->toBeNull()
        ->and($configuration->settings)->toBe(['scope' => 'account:read']);
});
