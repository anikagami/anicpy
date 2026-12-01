<?php

namespace App\Integrations\Contracts;

use App\Integrations\Data\ProviderCredentials;
use App\Integrations\Exceptions\ProviderException;
use SensitiveParameter;

/**
 * Authentication by authorization code, where the administrator is sent to the provider's own page and comes back to
 * the application's callback with a code.
 *
 * The application owns the round trip: it generates the state and the PKCE code verifier, remembers them for the
 * administrator's session, checks the state when the administrator returns and hands the code back. Implementations
 * only know their provider's addresses and parameters, and perform exactly one request per call.
 */
interface AuthorizationCodeProvider extends AuthenticationProvider
{
    /**
     * Build the address of the provider's authorization page, which the administrator is sent to.
     *
     * The code verifier is the secret the provider checks again when the code is exchanged. How it is turned into the
     * challenge sent now (as it is, or hashed) is the provider's own rule.
     *
     * @throws ProviderException When the provider is not configured.
     */
    public function authorizationUrl(string $state, #[SensitiveParameter] string $codeVerifier): string;

    /**
     * Exchange the code from the callback for credentials.
     *
     * @throws ProviderException When the provider refuses the code, cannot be reached or answers incompletely.
     */
    public function exchangeCode(#[SensitiveParameter] string $code, #[SensitiveParameter] string $codeVerifier): ProviderCredentials;
}
