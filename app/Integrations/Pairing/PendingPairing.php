<?php

namespace App\Integrations\Pairing;

/**
 * A pairing the administrator started on a provider's own page and has not come back from.
 *
 * The connection is the one a reconnect may replace the credentials of, and is null when an account is being added.
 */
final readonly class PendingPairing
{
    public function __construct(
        public string $provider,
        public ?int $connectionId,
    ) {}
}
