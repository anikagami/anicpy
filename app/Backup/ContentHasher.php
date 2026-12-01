<?php

namespace App\Backup;

/**
 * Reduces the fields of an entry that count as a change to the text that is hashed.
 *
 * Only the account's own record takes part, and which fields those are is the provider's to say: its entry format
 * names them (see EntryFormat). Anything describing the anime or manga itself stays out, however volatile it is: the
 * titles, the type, the airing status, the external IDs, the episode counts and the times a provider edited
 * something. Retrieval timestamps, pagination and request metadata never reach a canonical entry at all. The
 * selection is an explicit list rather than an exclusion list, so a new detail of the anime or manga can never
 * change a hash by accident.
 *
 * What is compared, how it is encoded and how it is hashed are all fixed by ListCanonicalizer::FORMAT_VERSION.
 * Changing any of them means a new format version, and hashes made under different versions are never compared
 * with each other: a stored version recorded under another format is read again from its stored entries and
 * hashed under the current one (see ListVersionReader), which is possible because every compared field is stored.
 */
final class ContentHasher
{
    /**
     * Get the fields of an entry that change detection compares, by name, in order of name.
     *
     * The values are the canonical ones, so two entries that mean the same thing return the same fields.
     *
     * @return array<string, mixed>
     */
    public function comparedFields(CanonicalEntry $entry): array
    {
        $fields = $entry->compared;

        ksort($fields, SORT_STRING);

        return $fields;
    }

    /**
     * Get the text that identifies an entry's state: its provider's ID of it and the fields that are compared.
     *
     * The text is JSON with sorted keys, no whitespace and no escaping of slashes or Unicode, so it is the same
     * bytes on every machine. A number without a fraction is written as an integer, whichever type held it. The ID
     * keeps the key it was first hashed under, for an anime and a manga alike, so that no stored hash changes. The key
     * is never shown: the name an entry's ID has in a snapshot file is the kind of list's (see MediaType::idKey()).
     */
    public function hashInput(CanonicalEntry $entry): string
    {
        return json_encode([
            'fields' => $this->comparedFields($entry),
            'provider_anime_id' => $entry->providerMediaId,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Get the SHA-256 hash of an entry's state, as 64 lowercase hexadecimal characters.
     */
    public function entryHash(CanonicalEntry $entry): string
    {
        return hash('sha256', $this->hashInput($entry));
    }

    /**
     * Get the SHA-256 hash of a complete list from the hashes of its entries.
     *
     * The list hash covers each entry's provider ID and entry hash in order of ID, so it changes exactly when
     * an entry is added, removed or changed, and not when the provider returns the same entries in another order.
     * The format version is part of the hashed text, so a list hashed under another format can never match.
     *
     * @param  array<int|string, string>  $entryHashes  Each entry's hash, by provider ID.
     */
    public function contentHash(array $entryHashes): string
    {
        $entries = [];

        foreach ($entryHashes as $providerMediaId => $hash) {
            $entries[] = [(string) $providerMediaId, $hash];
        }

        usort($entries, fn (array $a, array $b): int => strcmp($a[0], $b[0]));

        return hash('sha256', json_encode([
            'entries' => $entries,
            'format_version' => ListCanonicalizer::FORMAT_VERSION,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
