<?php

namespace App\Integrations\Data;

use App\Enums\MediaType;
use App\Integrations\Enums\AuthenticationFeature;
use App\Integrations\Enums\ListField;
use LogicException;

/**
 * What a provider supports, so that screens and comparisons can adapt to it.
 */
final readonly class ProviderCapabilities
{
    /**
     * @param  list<ListField>  $listFields  The personal list fields the provider supplies.
     * @param  list<AuthenticationFeature>  $authenticationFeatures  The optional authentication behaviors the provider supports.
     * @param  string|null  $retrievalNote  A caveat about what a backup of this provider reflects, shown with its connections.
     * @param  list<MediaType>  $mediaTypes  The kinds of list the provider can retrieve, which are anime alone unless it says more.
     */
    public function __construct(
        public array $listFields = [],
        public array $authenticationFeatures = [],
        public ?string $retrievalNote = null,
        public array $mediaTypes = [MediaType::Anime],
    ) {}

    /**
     * Determine whether the provider supplies the given personal list field.
     */
    public function supportsListField(ListField $field): bool
    {
        return in_array($field, $this->listFields, true);
    }

    /**
     * Determine whether the provider can retrieve the given kind of list.
     */
    public function supportsMediaType(MediaType $type): bool
    {
        return in_array($type, $this->mediaTypes, true);
    }

    /**
     * Refuse a kind of list the provider cannot retrieve.
     *
     * The backup engine only asks for the kinds a provider declares, so reaching this is a bug in the caller.
     *
     * @throws LogicException When the provider does not supply the kind of list.
     */
    public function assertSupportsMediaType(MediaType $type): void
    {
        if (! $this->supportsMediaType($type)) {
            throw new LogicException("The provider does not supply a list of {$type->value}.");
        }
    }

    /**
     * Determine whether the provider supports the given authentication feature.
     */
    public function supportsAuthenticationFeature(AuthenticationFeature $feature): bool
    {
        return in_array($feature, $this->authenticationFeatures, true);
    }
}
