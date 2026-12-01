<?php

namespace App\Integrations\Contracts;

use App\Integrations\Data\ProviderCredentials;
use App\Integrations\Exceptions\ProviderException;
use SensitiveParameter;

/**
 * Authentication by a personal access token (PAT) that the administrator supplies for one account.
 *
 * A PAT provider needs no per-installation configuration and has no OAuth steps, refresh token or
 * automatic renewal. Only the credential flow differs from the other types; once credentials exist,
 * retrieval uses the same MediaProvider contract.
 *
 * Adding an account:
 *  1. The administrator submits the account's token.
 *  2. credentialsFor() describes it as ProviderCredentials.
 *  3. MediaProvider::fetchAccount() validates it through the provider's identity lookup and supplies
 *     the stable external user ID. A rejected token raises ReauthorizationRequiredException and
 *     nothing is saved.
 *  4. The connection and the encrypted token are saved together.
 *
 * Replacing a token: an invalid or expired token leaves the connection requiring reauthorization
 * until the administrator supplies a replacement. The replacement goes through steps 2 and 3, and its
 * identity must match the connection's external user ID so that a different account's token can never
 * be attached to the connection's history.
 */
interface PersonalAccessTokenProvider extends AuthenticationProvider
{
    /**
     * Describe the credentials that a submitted token represents.
     *
     * Include the expiry and scopes when the provider can report them, and leave them null otherwise.
     * This does not prove the token is valid; validation is the identity lookup's job.
     *
     * @throws ProviderException When the token is malformed in a way the provider can detect locally.
     */
    public function credentialsFor(#[SensitiveParameter] string $token): ProviderCredentials;
}
