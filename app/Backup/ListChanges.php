<?php

namespace App\Backup;

/**
 * What changed between two versions of a list: the entries added, the entries removed, and the entries whose
 * personal record was modified, each in order of provider ID.
 */
final readonly class ListChanges
{
    /**
     * @param  list<CanonicalEntry>  $added  Entries only the newer list has.
     * @param  list<CanonicalEntry>  $removed  Entries only the older list has.
     * @param  list<EntryChange>  $updated  Entries in both lists whose compared fields differ.
     */
    public function __construct(
        public array $added = [],
        public array $removed = [],
        public array $updated = [],
    ) {}

    /**
     * Determine whether the two lists are the same.
     */
    public function isEmpty(): bool
    {
        return $this->added === [] && $this->removed === [] && $this->updated === [];
    }

    /**
     * Count the changes, as stored with a version and its snapshot.
     *
     * @return array{added: int, removed: int, updated: int}
     */
    public function summary(): array
    {
        return [
            'added' => count($this->added),
            'removed' => count($this->removed),
            'updated' => count($this->updated),
        ];
    }
}
