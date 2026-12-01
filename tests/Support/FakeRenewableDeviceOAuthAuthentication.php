<?php

namespace Tests\Support;

use App\Integrations\Contracts\RenewsCredentials;
use App\Integrations\Data\ProviderCredentials;

/**
 * A device authorization provider whose credentials can be renewed.
 */
class FakeRenewableDeviceOAuthAuthentication extends FakeDeviceOAuthAuthentication implements RenewsCredentials
{
    public function renewBeforeExpirySeconds(): int
    {
        return 0;
    }

    public function renew(ProviderCredentials $current): ProviderCredentials
    {
        return new ProviderCredentials('renewed-token', 'renewed-refresh-token');
    }
}
