<?php

namespace Tests\Support;

use App\Integrations\Contracts\AuthenticationProvider;
use App\Integrations\Enums\AuthenticationType;

/**
 * An authentication provider that declares a type but implements nothing type-specific.
 */
class FakeAuthenticationProvider implements AuthenticationProvider
{
    public function __construct(private readonly AuthenticationType $type = AuthenticationType::AuthorizationCode) {}

    public function type(): AuthenticationType
    {
        return $this->type;
    }
}
