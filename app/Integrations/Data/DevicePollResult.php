<?php

namespace App\Integrations\Data;

use App\Integrations\Enums\DevicePollOutcome;

/**
 * The outcome of polling a device code, carrying credentials only when it was approved.
 */
final readonly class DevicePollResult
{
    private function __construct(
        public DevicePollOutcome $outcome,
        public ?ProviderCredentials $credentials = null,
    ) {}

    public static function pending(): self
    {
        return new self(DevicePollOutcome::Pending);
    }

    public static function slowDown(): self
    {
        return new self(DevicePollOutcome::SlowDown);
    }

    public static function denied(): self
    {
        return new self(DevicePollOutcome::Denied);
    }

    public static function expired(): self
    {
        return new self(DevicePollOutcome::Expired);
    }

    public static function approved(ProviderCredentials $credentials): self
    {
        return new self(DevicePollOutcome::Approved, $credentials);
    }
}
