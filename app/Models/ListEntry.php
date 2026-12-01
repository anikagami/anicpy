<?php

namespace App\Models;

use Database\Factories\ListEntryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One entry of a list version, an anime or a manga, in its provider's own record.
 *
 * Entries are immutable once written; a changed list produces a new version with new rows. The provider's ID of the
 * anime or manga and the title are columns because every provider has them; everything else is the provider's flat
 * record in `data`, in the names that provider gives it (see EntryFormat).
 *
 * @property int $id
 * @property int $list_version_id
 * @property string $provider_media_id
 * @property string $title
 * @property array<string, mixed> $data
 * @property string $entry_hash
 */
#[Fillable([
    'list_version_id',
    'provider_media_id',
    'title',
    'data',
    'entry_hash',
])]
class ListEntry extends Model
{
    /** @use HasFactory<ListEntryFactory> */
    use HasFactory;

    /**
     * Indicates if the model should be timestamped.
     *
     * @var bool
     */
    public $timestamps = false;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'data' => 'array',
        ];
    }

    /**
     * Get one value of the entry's record, by its dotted path such as "status" or "note.body".
     */
    public function field(string $path): mixed
    {
        return data_get($this->data, $path);
    }

    /**
     * Get the list version this entry belongs to.
     *
     * @return BelongsTo<ListVersion, $this>
     */
    public function version(): BelongsTo
    {
        return $this->belongsTo(ListVersion::class, 'list_version_id');
    }
}
