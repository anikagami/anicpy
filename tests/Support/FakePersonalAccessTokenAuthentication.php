<?php

namespace Tests\Support;

use App\Integrations\Contracts\PersonalAccessTokenProvider;
use App\Integrations\Data\ProviderCredentials;
use App\Integrations\Enums\AuthenticationType;

/**
 * A personal access token provider that reports neither expiry nor scopes.
 */
class FakePersonalAccessTokenAuthentication implements PersonalAccessTokenProvider
{
    public function type(): AuthenticationType
    {
        return AuthenticationType::PersonalAccessToken;
    }

    public function credentialsFor(string $token): ProviderCredentials
    {
        return new ProviderCredentials($token);
    }
}
