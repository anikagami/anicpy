<?php

namespace App\Backup;

use App\Integrations\Data\MediaEntry;
use App\Integrations\ProviderRegistry;
use App\Models\ListEntry;
use App\Models\ListVersion;

/**
 * Reads a stored version of a list back into canonical form.
 *
 * Stored hashes are never trusted across formats. A version records the format its hashes were made under, but the
 * list it holds is complete, so it is always normalized and hashed again from its stored entries under the current
 * format, and the result is what gets compared. A version written before the algorithm last changed therefore
 * compares correctly against a list hashed today, and changing the algorithm needs no migration of stored data.
 * The stored hashes serve only as a shortcut for a version of the current format (see `isCurrentFormat()`).
 */
final class ListVersionReader
{
    public function __construct(private readonly ListCanonicalizer $canonicalizer, private readonly ProviderRegistry $registry) {}

    /**
     * Read the complete list of a stored version, hashed under the current format version.
     *
     * The entries are normalized by the entry format of the provider the version belongs to.
     */
    public function read(ListVersion $version): CanonicalList
    {
        $format = $this->registry->entryFormat($version->connection->provider, $version->media_type);

        $entries = $version->entries()
            ->lazyById(500)
            ->map(fn (ListEntry $row): CanonicalEntry => $this->canonicalizer->entry($format, $this->providerEntry($row)));

        return $this->canonicalizer->fromEntries($entries);
    }

    /**
     * Determine whether the version's stored hashes were made under the current format and can be compared as they are.
     */
    public function isCurrentFormat(ListVersion $version): bool
    {
        return $version->hash_format_version === ListCanonicalizer::FORMAT_VERSION;
    }

    private function providerEntry(ListEntry $row): MediaEntry
    {
        return new MediaEntry($row->provider_media_id, $row->title, $row->data);
    }
}
