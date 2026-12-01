<?php

namespace Tests\Support;

use App\Integrations\Contracts\DeviceOAuthProvider;
use App\Integrations\Data\DeviceAuthorizationGrant;
use App\Integrations\Data\DevicePollResult;
use App\Integrations\Enums\AuthenticationType;

/**
 * A device authorization provider that issues one grant and never approves it.
 */
class FakeDeviceOAuthAuthentication implements DeviceOAuthProvider
{
    public function type(): AuthenticationType
    {
        return AuthenticationType::DeviceOAuth;
    }

    public function requestDeviceAuthorization(): DeviceAuthorizationGrant
    {
        return new DeviceAuthorizationGrant('device-code', 'ABCD-1234', 'https://provider.test/device', null, 600, 5);
    }

    public function pollDeviceAuthorization(string $deviceCode): DevicePollResult
    {
        return DevicePollResult::pending();
    }
}
