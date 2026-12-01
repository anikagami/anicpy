<?php

namespace Tests\Support;

use App\Enums\MediaType;
use App\Integrations\Anica\AnicaEntryFormat;
use App\Integrations\Contracts\EntryFormat;
use App\Integrations\Contracts\MediaProvider;
use App\Integrations\Data\MediaList;
use App\Integrations\Data\ProviderCapabilities;
use App\Integrations\Data\ProviderCredentials;
use App\Integrations\Data\RemoteAccount;
use App\Integrations\Exceptions\ReauthorizationRequiredException;

/**
 * An in-memory provider whose accounts are looked up by token.
 */
class FakeAnimeProvider implements MediaProvider
{
    /**
     * @param  array<string, RemoteAccount>  $accounts  Accounts keyed by the token that authenticates them.
     * @param  array<string, MediaList>  $lists  Complete lists keyed by token.
     */
    public function __construct(
        private readonly string $identifier = 'fake',
        private readonly ProviderCapabilities $capabilities = new ProviderCapabilities,
        private readonly array $accounts = [],
        private readonly array $lists = [],
    ) {}

    public function identifier(): string
    {
        return $this->identifier;
    }

    public function name(): string
    {
        return ucfirst($this->identifier);
    }

    public function capabilities(): ProviderCapabilities
    {
        return $this->capabilities;
    }

    public function entryFormat(MediaType $type = MediaType::Anime): EntryFormat
    {
        return new AnicaEntryFormat;
    }

    public function fetchAccount(ProviderCredentials $credentials): RemoteAccount
    {
        return $this->accounts[$credentials->token]
            ?? throw new ReauthorizationRequiredException('The provider rejected the credentials.');
    }

    public function fetchList(ProviderCredentials $credentials, MediaType $type = MediaType::Anime): MediaList
    {
        $this->fetchAccount($credentials);

        return $this->lists[$credentials->token] ?? new MediaList;
    }
}
