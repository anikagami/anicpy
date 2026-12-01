<?php

namespace App\Backup;

/**
 * One compared field of an entry that differs between two versions of a list.
 */
final readonly class FieldChange
{
    /**
     * @param  string  $field  The compared field's name, for example "status" or "watched_episode_numbers".
     * @param  mixed  $before  The canonical value in the older list, null when the field was absent.
     * @param  mixed  $after  The canonical value in the newer list, null when the field is absent.
     */
    public function __construct(
        public string $field,
        public mixed $before,
        public mixed $after,
    ) {}
}
