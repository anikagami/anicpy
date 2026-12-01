<?php

namespace App\Backup;

use LogicException;

/**
 * Compares two versions of a list entry by entry.
 *
 * Entries are matched by provider ID, never by position or title, so a renamed anime is the same entry and
 * a reordered list is the same list. An ID only the newer list has was added, an ID only the older list has was
 * removed, and an ID in both whose entry hashes differ was updated. For an updated entry the compared fields are
 * diffed to keep the value each changed field had before and has now. Because only compared fields are diffed, a
 * change to catalog data is never reported.
 */
final class ListComparator
{
    public function __construct(private readonly ContentHasher $hasher = new ContentHasher) {}

    /**
     * Compare an older list with a newer one.
     *
     * @throws LogicException When the lists were hashed under different format versions, because their hashes
     *                        would not mean the same thing. Read a stored list again under the current format first.
     */
    public function compare(CanonicalList $before, CanonicalList $after): ListChanges
    {
        if ($before->hashFormatVersion !== $after->hashFormatVersion) {
            throw new LogicException("Lists hashed under format versions {$before->hashFormatVersion} and {$after->hashFormatVersion} cannot be compared.");
        }

        $added = [];
        $updated = [];

        foreach ($after->entries as $entry) {
            $previous = $before->entry($entry->providerMediaId);

            if ($previous === null) {
                $added[] = $entry;
            } elseif ($before->hashOf($previous) !== $after->hashOf($entry)) {
                $updated[] = new EntryChange($entry->providerMediaId, $entry->title, $this->fieldChanges($previous, $entry), $previous, $entry);
            }
        }

        $removed = array_values(array_filter(
            $before->entries,
            fn (CanonicalEntry $entry): bool => $after->entry($entry->providerMediaId) === null,
        ));

        return new ListChanges($added, $removed, $updated);
    }

    /**
     * Get the compared fields whose value differs between two states of the same entry.
     *
     * @return list<FieldChange>
     */
    public function fieldChanges(CanonicalEntry $before, CanonicalEntry $after): array
    {
        $previous = $this->hasher->comparedFields($before);
        $current = $this->hasher->comparedFields($after);
        $changes = [];

        foreach (array_unique([...array_keys($previous), ...array_keys($current)]) as $field) {
            $field = (string) $field;

            if (($previous[$field] ?? null) !== ($current[$field] ?? null)) {
                $changes[] = new FieldChange($field, $previous[$field] ?? null, $current[$field] ?? null);
            }
        }

        usort($changes, fn (FieldChange $a, FieldChange $b): int => strcmp($a->field, $b->field));

        return $changes;
    }
}
