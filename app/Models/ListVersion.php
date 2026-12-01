<?php

namespace App\Models;

use App\Enums\MediaType;
use Database\Factories\ListVersionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One distinct version of a connection's complete list of one kind of media.
 *
 * Only the current and previous versions are kept working in SQLite, so rows here are
 * prunable. The archived snapshot index does not depend on them.
 *
 * @property int $id
 * @property string $uuid
 * @property int $connection_id
 * @property MediaType $media_type
 * @property int $version_number
 * @property string $content_hash
 * @property int $hash_format_version
 * @property int $entry_count
 * @property array{added: int, removed: int, updated: int}|null $change_summary
 * @property Carbon $created_at
 */
#[Fillable([
    'connection_id',
    'media_type',
    'version_number',
    'content_hash',
    'hash_format_version',
    'entry_count',
    'change_summary',
])]
class ListVersion extends Model
{
    /** @use HasFactory<ListVersionFactory> */
    use HasFactory, HasUuids;

    public const UPDATED_AT = null;

    /**
     * Get the columns that should receive a generated UUID.
     *
     * @return array<int, string>
     */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /**
     * Get the route key for the model.
     */
    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'media_type' => MediaType::class,
            'version_number' => 'integer',
            'hash_format_version' => 'integer',
            'entry_count' => 'integer',
            'change_summary' => 'array',
        ];
    }

    /**
     * Get the connection this version belongs to.
     *
     * @return BelongsTo<Connection, $this>
     */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(Connection::class);
    }

    /**
     * Get the entries that make up this version of the list.
     *
     * @return HasMany<ListEntry, $this>
     */
    public function entries(): HasMany
    {
        return $this->hasMany(ListEntry::class);
    }
}
