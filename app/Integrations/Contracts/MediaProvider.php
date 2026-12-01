<?php

namespace App\Integrations\Contracts;

use App\Enums\MediaType;
use App\Integrations\Data\MediaList;
use App\Integrations\Data\ProviderCapabilities;
use App\Integrations\Data\ProviderCredentials;
use App\Integrations\Data\RemoteAccount;
use App\Integrations\Exceptions\ProviderException;
use App\Integrations\Exceptions\ReauthorizationRequiredException;
use LogicException;

/**
 * Read-only access to one provider that tracks anime, and possibly manga too.
 *
 * The backup engine depends only on this contract, so a new provider reuses the scheduling,
 * versioning, comparison and export logic by implementing it. A provider names the kinds of list it can retrieve in
 * its capabilities, and the engine only asks for those. Implementations keep every
 * provider-specific detail (HTTP calls, response keys, pagination) to themselves and receive
 * ready-to-use credentials, whatever authentication type produced them.
 */
interface MediaProvider
{
    /**
     * Get the stable identifier stored on connections, for example "anica".
     */
    public function identifier(): string;

    /**
     * Get the human-readable provider name.
     */
    public function name(): string;

    /**
     * Describe what this provider supports.
     */
    public function capabilities(): ProviderCapabilities;

    /**
     * Describe the shape of this provider's list entries of a kind of media: the record each of them is kept as, which
     * of its fields are the account's own data, and where the list finds the values it shows.
     *
     * @throws LogicException When the provider does not supply the kind of list.
     */
    public function entryFormat(MediaType $type = MediaType::Anime): EntryFormat;

    /**
     * Look up the account that the credentials belong to.
     *
     * This identity lookup validates credentials when an account is added or reconnected and
     * supplies the stable external user ID that keys the connection.
     *
     * @throws ReauthorizationRequiredException When the provider rejects the credentials.
     * @throws ProviderException When the lookup fails for any other reason.
     */
    public function fetchAccount(ProviderCredentials $credentials): RemoteAccount;

    /**
     * Retrieve the account's complete list of a kind of media.
     *
     * Implementations return a list only after verifying that every page was retrieved. A partial
     * or inconsistent retrieval must throw so that it can never be mistaken for the real list.
     *
     * @throws ReauthorizationRequiredException When the provider rejects the credentials.
     * @throws ProviderException When the list cannot be retrieved completely.
     * @throws LogicException When the provider does not supply the kind of list.
     */
    public function fetchList(ProviderCredentials $credentials, MediaType $type = MediaType::Anime): MediaList;
}
