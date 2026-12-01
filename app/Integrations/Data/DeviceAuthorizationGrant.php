<?php

namespace App\Integrations\Data;

use SensitiveParameter;

/**
 * A device code issued by a provider, with the details the administrator needs to approve it.
 */
final readonly class DeviceAuthorizationGrant
{
    /**
     * @param  int  $expiresIn  Seconds until the pairing session ends.
     * @param  int  $interval  Minimum seconds between polls.
     */
    public function __construct(
        #[SensitiveParameter] public string $deviceCode,
        public string $userCode,
        public string $verificationUri,
        public ?string $verificationUriComplete,
        public int $expiresIn,
        public int $interval,
    ) {}

    /**
     * Keep the device code out of dumps and logs.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'deviceCode' => '[redacted]',
            'userCode' => $this->userCode,
            'verificationUri' => $this->verificationUri,
            'verificationUriComplete' => $this->verificationUriComplete,
            'expiresIn' => $this->expiresIn,
            'interval' => $this->interval,
        ];
    }
}
