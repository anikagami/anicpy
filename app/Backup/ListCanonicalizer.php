<?php

namespace App\Backup;

use App\Integrations\Contracts\EntryFormat;
use App\Integrations\Data\MediaEntry;
use App\Integrations\Data\MediaList;
use InvalidArgumentException;

/**
 * Turns a provider's list into the canonical form that versions are compared, stored and exported in.
 *
 * The canonical form is versioned. FORMAT_VERSION covers everything that decides whether two lists are the same:
 * how each provider's entry format normalizes its values and which of them it compares, and how they are hashed (see
 * ContentHasher). Any change to those rules is a new format version, never an edit of the current one.
 *
 * What a normalized entry looks like belongs to the provider's entry format, because every provider keeps its entries
 * in its own record. This class applies the format to a whole list and knows nothing of any provider's fields.
 */
final class ListCanonicalizer
{
    /**
     * The version of the canonical form, stored with every version and snapshot that is derived from it.
     *
     * Format 3 keeps each provider's entries in the provider's own record, so what is compared is whatever the
     * provider's entry format says. MyAnimeList's record now holds its tags, priority and rewatch details too.
     */
    public const FORMAT_VERSION = 3;

    public function __construct(private readonly ContentHasher $hasher = new ContentHasher) {}

    /**
     * Normalize and hash a provider's complete list.
     *
     * @throws InvalidArgumentException When a value cannot be normalized.
     */
    public function canonicalize(EntryFormat $format, MediaList $list): CanonicalList
    {
        return $this->fromEntries(array_map(fn (MediaEntry $entry): CanonicalEntry => $this->entry($format, $entry), $list->entries));
    }

    /**
     * Hash a set of canonical entries as a complete list, under the current format version.
     *
     * @param  iterable<CanonicalEntry>  $entries
     *
     * @throws InvalidArgumentException When two entries share a provider ID.
     */
    public function fromEntries(iterable $entries): CanonicalList
    {
        $entryHashes = [];
        $all = [];

        foreach ($entries as $entry) {
            $entryHashes[$entry->providerMediaId] = $this->hasher->entryHash($entry);
            $all[] = $entry;
        }

        return new CanonicalList($all, $entryHashes, $this->hasher->contentHash($entryHashes), self::FORMAT_VERSION);
    }

    /**
     * Normalize one provider entry.
     *
     * @throws InvalidArgumentException When a value cannot be normalized.
     */
    public function entry(EntryFormat $format, MediaEntry $entry): CanonicalEntry
    {
        $fields = $format->normalize($entry->fields);

        return new CanonicalEntry($entry->providerMediaId, $entry->title, $fields, $format->comparedFields($fields));
    }
}
