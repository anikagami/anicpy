<?php

namespace App\Models;

use App\Enums\MediaType;
use Database\Factories\SnapshotFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Index entry for one gzip-compressed JSON archive file of a complete list of one kind of media.
 *
 * The index is independent of the prunable working list versions, so a snapshot remains
 * after its version has been rotated out of SQLite. The path is relative to the backups disk.
 *
 * @property int $id
 * @property string $uuid
 * @property int $connection_id
 * @property MediaType $media_type
 * @property int $version_number
 * @property string $path
 * @property string $content_hash
 * @property int $hash_format_version
 * @property string $file_checksum
 * @property int $size_bytes
 * @property int $entry_count
 * @property array{added: int, removed: int, updated: int}|null $change_summary
 * @property Carbon $created_at
 */
#[Fillable([
    'connection_id',
    'media_type',
    'version_number',
    'path',
    'content_hash',
    'hash_format_version',
    'file_checksum',
    'size_bytes',
    'entry_count',
    'change_summary',
])]
class Snapshot extends Model
{
    /** @use HasFactory<SnapshotFactory> */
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
            'size_bytes' => 'integer',
            'entry_count' => 'integer',
            'change_summary' => 'array',
        ];
    }

    /**
     * Get the connection this snapshot was taken for.
     *
     * @return BelongsTo<Connection, $this>
     */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(Connection::class);
    }
}
