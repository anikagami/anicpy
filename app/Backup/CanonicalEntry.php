<?php

namespace App\Backup;

use App\Enums\MediaType;

/**
 * One list entry in its canonical form: the single shape in which entries are compared, stored and exported.
 *
 * Every value is already normalized by the entry format of the entry's provider, so two entries that mean the same
 * thing are identical here. The entry is one flat record in that provider's own vocabulary. The account's own data is
 * what change detection looks at; the title and the details of the anime or manga itself are kept for display only, so an edit
 * at the provider never creates a version.
 */
final readonly class CanonicalEntry
{
    /**
     * @param  array<string, mixed>  $fields  The rest of the record, normalized, flat and in the order it is exported.
     * @param  array<string, mixed>  $compared  The values change detection compares, by name. They come from the fields
     *                                          and are never stored on their own.
     */
    public function __construct(
        public string $providerMediaId,
        public string $title,
        public array $fields,
        public array $compared,
    ) {}

    /**
     * Get the entry as it is exported: one flat record that starts with the provider's ID of the anime or manga, named
     * as the kind of list names it in a snapshot file, and the title.
     *
     * @return array<string, mixed>
     */
    public function toArray(MediaType $type = MediaType::Anime): array
    {
        return [
            $type->idKey() => $this->providerMediaId,
            'title' => $this->title,
            ...$this->fields,
        ];
    }
}
