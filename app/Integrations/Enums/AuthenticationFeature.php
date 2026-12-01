<?php

namespace App\Integrations\Enums;

/**
 * An optional authentication behavior that a provider declares through its capabilities.
 */
enum AuthenticationFeature: string
{
    /** Credentials are renewed automatically before they expire. */
    case CredentialRenewal = 'credential_renewal';

    /** The provider reports when credentials expire. */
    case ExpiryReporting = 'expiry_reporting';

    /** The provider reports the scopes that credentials grant. */
    case ScopeReporting = 'scope_reporting';
}
