<?php

namespace App\Integrations\Enums;

/**
 * How a provider authorizes access to an account.
 *
 * The values are persisted on credentials, so they must not change.
 */
enum AuthenticationType: string
{
    /** The administrator approves a pairing code in the provider's browser page; no per-installation setup. */
    case DeviceOAuth = 'device_oauth';

    /** OAuth with a redirect callback, using a client configured once per installation. */
    case AuthorizationCode = 'authorization_code';

    /** The administrator supplies a token issued by the provider for one account. */
    case PersonalAccessToken = 'pat';
}
