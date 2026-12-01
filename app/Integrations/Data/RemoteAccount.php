<?php

namespace App\Integrations\Data;

/**
 * An account as the provider identifies it.
 */
final readonly class RemoteAccount
{
    /**
     * @param  string  $id  The provider's stable external user ID, which never changes when the username does.
     */
    public function __construct(
        public string $id,
        public string $username,
    ) {}
}
