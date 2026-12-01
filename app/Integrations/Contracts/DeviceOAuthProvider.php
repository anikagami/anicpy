<?php

namespace App\Integrations\Contracts;

use App\Integrations\Data\DeviceAuthorizationGrant;
use App\Integrations\Data\DevicePollResult;
use App\Integrations\Exceptions\ProviderException;

/**
 * Authentication by device authorization, where the administrator approves a pairing code in the
 * provider's browser page.
 *
 * Polling is specific to this type. Implementations perform exactly one request per call and
 * never sleep or loop: the application owns the polling interval and expiration, enforces them
 * across concurrent polls, and decides when to poll again.
 */
interface DeviceOAuthProvider extends AuthenticationProvider
{
    /**
     * Request a device code and the details the administrator needs to approve it.
     *
     * @throws ProviderException When the provider refuses or cannot be reached.
     */
    public function requestDeviceAuthorization(): DeviceAuthorizationGrant;

    /**
     * Poll once for the outcome of the pairing request.
     *
     * Approval, pending, slow-down, denial and expiry are normal outcomes, not errors.
     *
     * @throws ProviderException When the poll fails in a way that does not end the session.
     */
    public function pollDeviceAuthorization(string $deviceCode): DevicePollResult;
}
