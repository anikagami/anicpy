<?php

namespace App\Backup;

use Countable;
use InvalidArgumentException;

/**
 * A complete list in canonical form: every entry normalized and ordered by provider ID, with the hash of each
 * entry and of the list as a whole.
 *
 * The order is by the binary comparison of the IDs, which is total and the same on every machine, so the same
 * entries always produce the same sequence however the provider ordered them. The hashes were made under the
 * format version the list carries, and a list is only ever compared with one of the same format.
 */
final readonly class CanonicalList implements Countable
{
    /**
     * @var list<CanonicalEntry>
     */
    public array $entries;

    /**
     * @var array<int|string, CanonicalEntry>
     */
    private array $index;

    /**
     * @param  iterable<CanonicalEntry>  $entries
     * @param  array<int|string, string>  $entryHashes  Each entry's hash, by provider ID.
     * @param  string  $contentHash  The hash of the complete list.
     * @param  int  $hashFormatVersion  The format version the hashes were made under.
     *
     * @throws InvalidArgumentException When two entries share a provider ID.
     */
    public function __construct(
        iterable $entries,
        private array $entryHashes,
        public string $contentHash,
        public int $hashFormatVersion,
    ) {
        $index = [];

        foreach ($entries as $entry) {
            if (isset($index[$entry->providerMediaId])) {
                throw new InvalidArgumentException("The list contains provider ID [{$entry->providerMediaId}] more than once.");
            }

            $index[$entry->providerMediaId] = $entry;
        }

        $sorted = array_values($index);
        usort($sorted, fn (CanonicalEntry $a, CanonicalEntry $b): int => strcmp($a->providerMediaId, $b->providerMediaId));

        $this->entries = $sorted;
        $this->index = $index;
    }

    /**
     * Get the entry for a provider ID, if the list has one.
     */
    public function entry(string $providerMediaId): ?CanonicalEntry
    {
        return $this->index[$providerMediaId] ?? null;
    }

    /**
     * Get the hash of one of this list's entries.
     */
    public function hashOf(CanonicalEntry $entry): string
    {
        return $this->entryHashes[$entry->providerMediaId];
    }

    /**
     * Get the number of entries in the list.
     */
    public function count(): int
    {
        return count($this->entries);
    }
}
