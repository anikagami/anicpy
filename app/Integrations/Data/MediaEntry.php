<?php

namespace App\Integrations\Data;

use InvalidArgumentException;

/**
 * One entry of an account's list, as its provider keeps it, as one flat record.
 *
 * The provider ID and the title are the only things every provider shares: the ID matches entries across
 * versions and the title is what the list shows. The rest is the provider's own record, in the provider's own
 * vocabulary and with the values its API gives, which the provider's entry format (see EntryFormat) normalizes. A
 * provider never has to supply a field another provider has.
 */
final readonly class MediaEntry
{
    /**
     * @param  string  $providerMediaId  The provider's stable ID, used to match entries across versions.
     * @param  string  $title  The title to display.
     * @param  array<string, mixed>  $fields  The rest of the record, flat, keyed by the provider's own names.
     */
    public function __construct(
        public string $providerMediaId,
        public string $title,
        public array $fields = [],
    ) {
        if ($providerMediaId === '') {
            throw new InvalidArgumentException('An entry requires a provider ID.');
        }
    }
}
