<?php

namespace App\Integrations;

use App\Enums\MediaType;
use App\Integrations\Contracts\AuthenticationProvider;
use App\Integrations\Contracts\AuthorizationCodeProvider;
use App\Integrations\Contracts\DeviceOAuthProvider;
use App\Integrations\Contracts\EntryFormat;
use App\Integrations\Contracts\MediaProvider;
use App\Integrations\Contracts\PersonalAccessTokenProvider;
use App\Integrations\Contracts\RenewsCredentials;
use App\Integrations\Data\ProviderCapabilities;
use App\Integrations\Enums\AuthenticationFeature;
use App\Integrations\Enums\AuthenticationType;
use App\Integrations\Exceptions\UnknownProviderException;
use Closure;
use Illuminate\Contracts\Container\Container;
use LogicException;

/**
 * Resolves each provider's retrieval and authentication implementations by identifier.
 *
 * The backup engine and the screens ask the registry for a provider by the identifier stored on a
 * connection, so they never name a concrete provider. Implementations are created lazily and checked
 * for consistency the first time a provider is used, so a provider that contradicts its own
 * capabilities fails loudly instead of misbehaving during a backup.
 */
final class ProviderRegistry
{
    /**
     * @var array<string, array{retrieval: class-string<MediaProvider>|Closure, authentication: class-string<AuthenticationProvider>|Closure}>
     */
    private array $definitions = [];

    /**
     * @var array<string, array{retrieval: MediaProvider, authentication: AuthenticationProvider}>
     */
    private array $resolved = [];

    public function __construct(private readonly Container $container) {}

    /**
     * Register a provider's implementations under its identifier.
     *
     * Each implementation is a class name resolved through the container, or a closure that
     * receives the container and returns the implementation.
     *
     * @param  class-string<MediaProvider>|Closure  $retrieval
     * @param  class-string<AuthenticationProvider>|Closure  $authentication
     */
    public function register(string $identifier, string|Closure $retrieval, string|Closure $authentication): void
    {
        $this->definitions[$identifier] = ['retrieval' => $retrieval, 'authentication' => $authentication];

        unset($this->resolved[$identifier]);
    }

    /**
     * Determine whether a provider is registered under the identifier.
     */
    public function has(string $identifier): bool
    {
        return isset($this->definitions[$identifier]);
    }

    /**
     * Get the name to show for a provider, or the identifier itself when the provider is no longer registered, so that
     * the connections it left behind can still be labeled.
     */
    public function displayName(string $identifier): string
    {
        return $this->has($identifier) ? $this->retrieval($identifier)->name() : $identifier;
    }

    /**
     * Get the URL of a provider's logo, or null when it has none.
     *
     * The logo is the image `public/{identifier}.png`, so that adding a provider's logo is just adding the file.
     */
    public function logo(string $identifier): ?string
    {
        return preg_match('/^[a-z0-9_-]+$/', $identifier) === 1 && is_file(public_path("{$identifier}.png"))
            ? asset("{$identifier}.png")
            : null;
    }

    /**
     * Get the identifiers of every registered provider.
     *
     * @return list<string>
     */
    public function identifiers(): array
    {
        return array_map(strval(...), array_keys($this->definitions));
    }

    /**
     * Get the provider's retrieval implementation.
     *
     * @throws UnknownProviderException When no provider is registered under the identifier.
     * @throws LogicException When the provider contradicts its own declarations.
     */
    public function retrieval(string $identifier): MediaProvider
    {
        return $this->resolve($identifier)['retrieval'];
    }

    /**
     * Get the provider's authentication implementation.
     *
     * @throws UnknownProviderException When no provider is registered under the identifier.
     * @throws LogicException When the provider contradicts its own declarations.
     */
    public function authentication(string $identifier): AuthenticationProvider
    {
        return $this->resolve($identifier)['authentication'];
    }

    /**
     * Get what the provider supports.
     *
     * @throws UnknownProviderException When no provider is registered under the identifier.
     * @throws LogicException When the provider contradicts its own declarations.
     */
    public function capabilities(string $identifier): ProviderCapabilities
    {
        return $this->retrieval($identifier)->capabilities();
    }

    /**
     * Get the shape of the provider's list entries of a kind of media.
     *
     * @throws UnknownProviderException When no provider is registered under the identifier.
     * @throws LogicException When the provider contradicts its own declarations, or does not supply the kind of list.
     */
    public function entryFormat(string $identifier, MediaType $type = MediaType::Anime): EntryFormat
    {
        return $this->retrieval($identifier)->entryFormat($type);
    }

    /**
     * Get the kinds of list the provider can retrieve.
     *
     * @return list<MediaType>
     *
     * @throws UnknownProviderException When no provider is registered under the identifier.
     * @throws LogicException When the provider contradicts its own declarations.
     */
    public function mediaTypes(string $identifier): array
    {
        return $this->capabilities($identifier)->mediaTypes;
    }

    /**
     * Get how the provider authenticates accounts.
     *
     * @throws UnknownProviderException When no provider is registered under the identifier.
     * @throws LogicException When the provider contradicts its own declarations.
     */
    public function authenticationType(string $identifier): AuthenticationType
    {
        return $this->authentication($identifier)->type();
    }

    /**
     * @return array{retrieval: MediaProvider, authentication: AuthenticationProvider}
     */
    private function resolve(string $identifier): array
    {
        if (isset($this->resolved[$identifier])) {
            return $this->resolved[$identifier];
        }

        if (! $this->has($identifier)) {
            throw new UnknownProviderException("Provider [{$identifier}] is not registered.");
        }

        $definition = $this->definitions[$identifier];

        $retrieval = $this->instantiate($identifier, $definition['retrieval'], MediaProvider::class);
        $authentication = $this->instantiate($identifier, $definition['authentication'], AuthenticationProvider::class);

        $this->assertConsistent($identifier, $retrieval, $authentication);

        return $this->resolved[$identifier] = ['retrieval' => $retrieval, 'authentication' => $authentication];
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>|Closure  $definition
     * @param  class-string<T>  $contract
     * @return T
     */
    private function instantiate(string $identifier, string|Closure $definition, string $contract): object
    {
        $instance = $definition instanceof Closure ? $definition($this->container) : $this->container->make($definition);

        if (! $instance instanceof $contract) {
            throw new LogicException("Provider [{$identifier}] must supply an implementation of [{$contract}].");
        }

        return $instance;
    }

    private function assertConsistent(string $identifier, MediaProvider $retrieval, AuthenticationProvider $authentication): void
    {
        if ($retrieval->identifier() !== $identifier) {
            throw new LogicException("Provider registered as [{$identifier}] identifies itself as [{$retrieval->identifier()}].");
        }

        $type = $authentication->type();

        $required = match ($type) {
            AuthenticationType::DeviceOAuth => DeviceOAuthProvider::class,
            AuthenticationType::PersonalAccessToken => PersonalAccessTokenProvider::class,
            AuthenticationType::AuthorizationCode => AuthorizationCodeProvider::class,
        };

        if (! $authentication instanceof $required) {
            throw new LogicException("Provider [{$identifier}] declares {$type->value} authentication but does not implement [{$required}].");
        }

        $declaresRenewal = $retrieval->capabilities()->supportsAuthenticationFeature(AuthenticationFeature::CredentialRenewal);

        if ($declaresRenewal !== $authentication instanceof RenewsCredentials) {
            throw new LogicException($declaresRenewal
                ? "Provider [{$identifier}] declares credential renewal but its authentication does not implement [".RenewsCredentials::class.'].'
                : "Provider [{$identifier}] can renew credentials but does not declare credential renewal.");
        }
    }
}
