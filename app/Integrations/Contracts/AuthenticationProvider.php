<?php

namespace App\Integrations\Contracts;

use App\Integrations\Enums\AuthenticationType;

/**
 * The authentication layer of one provider.
 *
 * It obtains credentials for an account in the way its authentication type requires. Type-specific
 * steps live in the contract for that type, while retrieval is identical for every type: the backup
 * engine hands the resulting credentials to the provider's MediaProvider.
 */
interface AuthenticationProvider
{
    /**
     * Declare how this provider authenticates accounts.
     */
    public function type(): AuthenticationType;
}
