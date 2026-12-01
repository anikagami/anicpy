<?php

namespace App\Integrations\Contracts;

use App\Integrations\Data\ProviderCredentials;
use App\Integrations\Exceptions\ReauthorizationRequiredException;
use App\Models\Connection;

/**
 * Supplies credentials that are usable right now for one connection.
 *
 * The backup engine asks for credentials through this contract and never inspects the
 * authentication type: renewable credentials are renewed when they are about to expire, and
 * credentials that cannot be used or renewed require reauthorization.
 */
interface CredentialSupplier
{
    /**
     * Get usable credentials for the connection.
     *
     * @throws ReauthorizationRequiredException When the connection has no credentials, or its credentials
     *                                          are rejected, expired without renewal, or cannot be renewed.
     */
    public function usableCredentials(Connection $connection): ProviderCredentials;
}
