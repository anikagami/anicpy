<?php

namespace Tests\Support;

use App\Backup\ListCanonicalizer;
use App\Enums\MediaType;
use App\Integrations\Anica\AnicaEntryFormat;
use App\Integrations\Data\MediaList;
use App\Integrations\ProviderRegistry;
use App\Models\Connection;
use App\Models\ListEntry;
use App\Models\ListVersion;

/**
 * Stores lists as working versions of a connection, the way a finished backup leaves them.
 */
class StoredVersions
{
    /**
     * Store a list as one version of the connection, with the hashes of the current format.
     *
     * The list is in Anica's record unless the connection's provider is registered with a format of its own.
     *
     * The connection's version pointers are left alone.
     */
    public static function store(Connection $connection, MediaList $list, int $versionNumber = 1, MediaType $type = MediaType::Anime): ListVersion
    {
        $registry = app(ProviderRegistry::class);
        $format = $registry->has($connection->provider) ? $registry->entryFormat($connection->provider, $type) : new AnicaEntryFormat;
        $canonical = app(ListCanonicalizer::class)->canonicalize($format, $list);

        $version = ListVersion::factory()->for($connection)->create([
            'media_type' => $type,
            'version_number' => $versionNumber,
            'content_hash' => $canonical->contentHash,
            'hash_format_version' => $canonical->hashFormatVersion,
            'entry_count' => count($canonical),
        ]);

        foreach ($canonical->entries as $entry) {
            ListEntry::factory()->for($version, 'version')->create([
                'provider_media_id' => $entry->providerMediaId,
                'title' => $entry->title,
                'data' => $entry->fields,
                'entry_hash' => $canonical->hashOf($entry),
            ]);
        }

        return $version;
    }
}
