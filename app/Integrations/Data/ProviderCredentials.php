<?php

namespace App\Integrations\Data;

use Carbon\CarbonImmutable;
use SensitiveParameter;

/**
 * Credentials ready to be used against a provider, whichever authentication type produced them.
 *
 * The token is an OAuth access token or a personal access token. Only renewable OAuth credentials
 * have a refresh token, and expiry and scopes are present only when the provider reports them.
 */
final readonly class ProviderCredentials
{
    /**
     * @param  list<string>|null  $scopes
     * @param  array<string, mixed>  $metadata  Account-level authentication details.
     */
    public function __construct(
        #[SensitiveParameter] public string $token,
        #[SensitiveParameter] public ?string $refreshToken = null,
        public ?CarbonImmutable $expiresAt = null,
        public ?array $scopes = null,
        public array $metadata = [],
    ) {}

    /**
     * Determine whether the token expires within the given number of seconds, or already has.
     *
     * Credentials without a known expiry never expire.
     */
    public function expiresWithin(int $seconds): bool
    {
        return $this->expiresAt !== null
            && $this->expiresAt->lessThanOrEqualTo(CarbonImmutable::now()->addSeconds($seconds));
    }

    /**
     * Keep secrets out of dumps and logs.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'token' => '[redacted]',
            'refreshToken' => $this->refreshToken === null ? null : '[redacted]',
            'expiresAt' => $this->expiresAt,
            'scopes' => $this->scopes,
            'metadata' => '[redacted]',
        ];
    }
}
