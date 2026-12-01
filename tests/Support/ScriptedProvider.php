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
use App\Integrations\ProviderRegistry;
use App\Models\Connection;
use App\Models\Credential;
use Closure;
use Throwable;

/**
 * A provider whose list, or failure, a test sets between backups, and that records which tokens it was asked with.
 */
class ScriptedProvider implements MediaProvider
{
    /**
     * The list returned by the next retrieval.
     */
    public MediaList $list;

    /**
     * The lists of the other kinds of media that the next retrievals return, by the kind's value.
     *
     * @var array<string, MediaList>
     */
    public array $otherLists = [];

    /**
     * The kinds of list the provider says it can retrieve.
     *
     * @var list<MediaType>
     */
    public array $mediaTypes = [MediaType::Anime];

    /**
     * What the next retrieval throws instead of returning the list.
     */
    public ?Throwable $failure = null;

    /**
     * What runs during every retrieval, before it returns the list or throws the failure.
     */
    public ?Closure $whileFetching = null;

    /**
     * The token of every retrieval, in order.
     *
     * @var list<string>
     */
    public array $tokensUsed = [];

    /**
     * The kind of list of every retrieval, in order.
     *
     * @var list<MediaType>
     */
    public array $typesFetched = [];

    public function __construct(private readonly string $identifier = 'scripted')
    {
        $this->list = new MediaList;
    }

    /**
     * Register a new scripted provider with the application, authenticated by personal access tokens.
     */
    public static function register(string $identifier = 'scripted'): self
    {
        $provider = new self($identifier);

        app(ProviderRegistry::class)->register($identifier, fn (): self => $provider, FakePersonalAccessTokenAuthentication::class);

        return $provider;
    }

    /**
     * Create a connected account of this provider, with its own personal access token.
     *
     * @param  array<string, mixed>  $attributes  Connection attributes to replace.
     */
    public function connection(string $token = 'token', array $attributes = []): Connection
    {
        $connection = Connection::factory()->create(array_merge(['provider' => $this->identifier], $attributes));
        Credential::factory()->for($connection)->personalAccessToken()->create(['token' => $token]);

        return $connection;
    }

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
        return new ProviderCapabilities(mediaTypes: $this->mediaTypes);
    }

    public function entryFormat(MediaType $type = MediaType::Anime): EntryFormat
    {
        return new AnicaEntryFormat;
    }

    public function fetchAccount(ProviderCredentials $credentials): RemoteAccount
    {
        return new RemoteAccount('1', 'scripted');
    }

    public function fetchList(ProviderCredentials $credentials, MediaType $type = MediaType::Anime): MediaList
    {
        $this->tokensUsed[] = $credentials->token;
        $this->typesFetched[] = $type;

        if ($this->whileFetching !== null) {
            ($this->whileFetching)();
        }

        if ($this->failure !== null) {
            throw $this->failure;
        }

        return $type === MediaType::Anime ? $this->list : ($this->otherLists[$type->value] ?? new MediaList);
    }
}
