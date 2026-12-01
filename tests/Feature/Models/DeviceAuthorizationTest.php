<?php

use App\Enums\DeviceAuthorizationState;
use App\Models\Connection;
use App\Models\DeviceAuthorization;
use App\Models\ProviderConfiguration;
use Illuminate\Support\Facades\DB;

test('the device code is encrypted at rest and hidden from serialization', function () {
    $authorization = DeviceAuthorization::factory()->create(['device_code' => 'device-code-value']);

    $stored = DB::table('device_authorizations')->where('id', $authorization->id)->value('device_code');

    expect($stored)->not->toContain('device-code-value')
        ->and($authorization->fresh()->device_code)->toBe('device-code-value')
        ->and($authorization->fresh()->toArray())->not->toHaveKey('device_code');
});

test('shows the user code with a hyphen in the middle, without changing the stored code', function (string $received, string $shown) {
    $authorization = DeviceAuthorization::factory()->create(['user_code' => $received]);

    expect($authorization->displayUserCode())->toBe($shown)
        ->and($authorization->fresh()->user_code)->toBe($received);
})->with([
    'a code without a hyphen' => ['ABCD1234', 'ABCD-1234'],
    'a code that already has one' => ['ABCD-1234', 'ABCD-1234'],
    'a hyphen in the wrong place' => ['ABC-D1234', 'ABCD-1234'],
    'another separator' => ['ABCD_1234', 'ABCD-1234'],
    'letters in lower case' => ['abcd 1234', 'abcd-1234'],
    'a code that is shorter' => ['ABC123', 'ABC123'],
    'a code that is longer' => ['ABCDE-12345', 'ABCDE-12345'],
]);

test('a new request is pending with the default five second polling interval', function () {
    $authorization = DeviceAuthorization::query()->create([
        'provider_configuration_id' => ProviderConfiguration::factory()->create()->id,
        'device_code' => 'device-code',
        'user_code' => 'ABCD-1234',
        'verification_uri' => 'https://issuer.default.test/oauth2/device',
        'expires_at' => now()->addSeconds(600),
    ]);

    expect($authorization->state)->toBe(DeviceAuthorizationState::Pending)
        ->and($authorization->polling_interval)->toBe(5)
        ->and($authorization->next_poll_at)->toBeNull()
        ->and($authorization->connection_id)->toBeNull();
});

test('a request keeps its expiry and next permitted poll time', function () {
    $this->freezeSecond();

    $authorization = DeviceAuthorization::factory()->create([
        'expires_at' => now()->addSeconds(600),
        'next_poll_at' => now()->addSeconds(5),
    ])->fresh();

    expect($authorization->expires_at->equalTo(now()->addSeconds(600)))->toBeTrue()
        ->and($authorization->next_poll_at->equalTo(now()->addSeconds(5)))->toBeTrue();
});

test('a reconnect request records the connection it may attach credentials to', function () {
    $connection = Connection::factory()->create();

    $authorization = DeviceAuthorization::factory()->create(['connection_id' => $connection->id]);

    expect($authorization->connection->is($connection))->toBeTrue()
        ->and($authorization->providerConfiguration)->toBeInstanceOf(ProviderConfiguration::class);
});

test('requests are removed with their provider configuration', function () {
    $authorization = DeviceAuthorization::factory()->create();

    $authorization->providerConfiguration->delete();

    expect(DeviceAuthorization::query()->count())->toBe(0);
});
