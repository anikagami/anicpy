<?php

use App\Integrations\Data\DeviceAuthorizationGrant;
use App\Integrations\Data\DevicePollResult;
use App\Integrations\Data\ProviderCredentials;
use App\Integrations\Enums\DevicePollOutcome;

test('only an approved poll carries credentials', function () {
    $credentials = new ProviderCredentials('access-token', 'refresh-token');

    expect(DevicePollResult::approved($credentials)->outcome)->toBe(DevicePollOutcome::Approved)
        ->and(DevicePollResult::approved($credentials)->credentials)->toBe($credentials)
        ->and(DevicePollResult::pending()->outcome)->toBe(DevicePollOutcome::Pending)
        ->and(DevicePollResult::slowDown()->outcome)->toBe(DevicePollOutcome::SlowDown)
        ->and(DevicePollResult::denied()->outcome)->toBe(DevicePollOutcome::Denied)
        ->and(DevicePollResult::expired()->outcome)->toBe(DevicePollOutcome::Expired)
        ->and(DevicePollResult::pending()->credentials)->toBeNull()
        ->and(DevicePollResult::denied()->credentials)->toBeNull();
});

test('the device code stays out of dumps while the user code is shown', function () {
    $grant = new DeviceAuthorizationGrant('device-code-secret', 'ABCD-1234', 'https://issuer.default.test/oauth2/device', null, 600, 5);

    ob_start();
    var_dump($grant);
    $dump = ob_get_clean();

    expect($dump)->not->toContain('device-code-secret')
        ->and($dump)->toContain('ABCD-1234');
});
