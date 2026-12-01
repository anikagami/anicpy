<?php

namespace App\Integrations\Data;

use Countable;
use InvalidArgumentException;

/**
 * An account's complete, verified list.
 *
 * An empty list is valid: it is the real state of an account with no entries. A provider returns
 * a list only after confirming it is complete, never to represent a partial retrieval.
 */
final readonly class MediaList implements Countable
{
    /**
     * @var list<MediaEntry>
     */
    public array $entries;

    /**
     * @param  iterable<MediaEntry>  $entries
     *
     * @throws InvalidArgumentException When two entries share a provider ID.
     */
    public function __construct(iterable $entries = [])
    {
        $seen = [];
        $list = [];

        foreach ($entries as $entry) {
            if (isset($seen[$entry->providerMediaId])) {
                throw new InvalidArgumentException("The list contains provider ID [{$entry->providerMediaId}] more than once.");
            }

            $seen[$entry->providerMediaId] = true;
            $list[] = $entry;
        }

        $this->entries = $list;
    }

    /**
     * Get the number of entries in the list.
     */
    public function count(): int
    {
        return count($this->entries);
    }
}
