<?php

namespace App\Integrations\Exceptions;

/**
 * The credentials were rejected, revoked or can no longer be renewed.
 *
 * The account must be authorized again (a fresh device authorization, or a replacement personal
 * access token) before it can be backed up.
 */
class ReauthorizationRequiredException extends ProviderException {}
