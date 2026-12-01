<?php

namespace App\Backup;

/**
 * An entry that exists in both versions of a list but was changed, with each field that differs.
 */
final readonly class EntryChange
{
    /**
     * @param  string  $title  The entry's title in the newer list, for display.
     * @param  list<FieldChange>  $fields  The fields that differ, ordered by name.
     * @param  CanonicalEntry|null  $before  The whole entry in the older list, so that what did not change, such as the
     *                                       watched count beside changed episode numbers, can be shown with what did.
     * @param  CanonicalEntry|null  $after  The whole entry in the newer list.
     */
    public function __construct(
        public string $providerMediaId,
        public string $title,
        public array $fields,
        public ?CanonicalEntry $before = null,
        public ?CanonicalEntry $after = null,
    ) {}
}
