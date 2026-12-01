<?php

namespace App\Integrations\Contracts;

use App\Integrations\Data\ProviderCredentials;
use App\Integrations\Exceptions\ProviderException;
use App\Integrations\Exceptions\ReauthorizationRequiredException;

/**
 * Optional capability of an authentication provider whose credentials can be renewed automatically.
 *
 * Providers without it (a personal access token, for example) have their credentials replaced by
 * the administrator instead.
 */
interface RenewsCredentials
{
    /**
     * Get how many seconds before the access token expires it is renewed.
     *
     * A provider whose expiry time cannot be fully trusted asks for a longer lead. Renewal that early is only an
     * attempt: while the token still has time left, a renewal that failed with the credentials untouched is tried
     * again at the next request and the current token is used meanwhile.
     */
    public function renewBeforeExpirySeconds(): int;

    /**
     * Exchange credentials that are expiring for a fresh set.
     *
     * Renewal may invalidate the credentials it replaces, so the caller must serialize renewals per
     * connection, persist the result before releasing its lock, and never retry a renewal whose
     * outcome is unknown.
     *
     * @throws ReauthorizationRequiredException When the provider rejects the credentials, or the
     *                                          outcome of the renewal is ambiguous.
     * @throws ProviderException When renewal fails for any other reason and the credentials are untouched.
     */
    public function renew(ProviderCredentials $current): ProviderCredentials;
}
