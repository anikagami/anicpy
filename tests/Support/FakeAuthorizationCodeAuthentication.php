<?php

namespace Tests\Support;

use App\Integrations\Contracts\AuthorizationCodeProvider;
use App\Integrations\Data\ProviderCredentials;
use App\Integrations\Enums\AuthenticationType;
use App\Integrations\Exceptions\ProviderException;

/**
 * An authorization code provider that remembers what it was asked and turns the code "valid" into the token
 * "token-for-valid". Any other code is refused.
 */
class FakeAuthorizationCodeAuthentication implements AuthorizationCodeProvider
{
    public ?string $state = null;

    public ?string $codeVerifier = null;

    /**
     * @var list<array{code: string, codeVerifier: string}>
     */
    public array $exchanges = [];

    public function type(): AuthenticationType
    {
        return AuthenticationType::AuthorizationCode;
    }

    public function authorizationUrl(string $state, string $codeVerifier): string
    {
        $this->state = $state;
        $this->codeVerifier = $codeVerifier;

        return "https://provider.test/authorize?state={$state}";
    }

    public function exchangeCode(string $code, string $codeVerifier): ProviderCredentials
    {
        $this->exchanges[] = ['code' => $code, 'codeVerifier' => $codeVerifier];

        return $code === 'valid'
            ? new ProviderCredentials('token-for-valid', 'refresh-for-valid', now()->addDays(31)->toImmutable())
            : throw new ProviderException('The provider refused the authorization code (invalid_grant).');
    }
}
