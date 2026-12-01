<?php

namespace App\Integrations\Pairing;

use App\Enums\DeviceAuthorizationState;
use App\Models\Connection;
use Carbon\CarbonImmutable;

/**
 * Where a pairing session stands after a poll.
 *
 * A pending session may carry a message when the latest check could not reach the provider; the
 * session continues and the next permitted poll will try again. A failed session carries the reason
 * it could not be completed. Messages are already sanitized. A completed session carries the connection
 * it created, or the existing connection it reconnected.
 */
final readonly class PairingProgress
{
    public function __construct(
        public DeviceAuthorizationState $state,
        public ?CarbonImmutable $nextPollAt = null,
        public ?string $message = null,
        public ?Connection $connection = null,
        public bool $reconnected = false,
    ) {}

    /**
     * Determine whether the administrator has yet to approve the session.
     */
    public function isPending(): bool
    {
        return $this->state === DeviceAuthorizationState::Pending;
    }
}
