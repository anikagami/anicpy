<?php

namespace App\Models;

use App\Enums\MediaType;
use Database\Factories\ConnectionListFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One kind of list, anime or manga, that a connection keeps at its provider, with where its backups stand.
 *
 * Each list has its own history: its working versions, the pointers to the current and the previous one, and the
 * times of its last sync and its last change. A list that is not enabled is not backed up, and what it has stored
 * stays where it is.
 *
 * @property int $id
 * @property int $connection_id
 * @property MediaType $media_type
 * @property bool $enabled
 * @property int|null $current_version_id
 * @property int|null $previous_version_id
 * @property Carbon|null $last_synced_at
 * @property Carbon|null $last_changed_at
 */
#[Fillable([
    'connection_id',
    'media_type',
    'enabled',
    'current_version_id',
    'previous_version_id',
    'last_synced_at',
    'last_changed_at',
])]
class ConnectionList extends Model
{
    /** @use HasFactory<ConnectionListFactory> */
    use HasFactory;

    /**
     * Indicates if the model should be timestamped.
     *
     * @var bool
     */
    public $timestamps = false;

    /**
     * The model's default attribute values.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'enabled' => true,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'media_type' => MediaType::class,
            'enabled' => 'boolean',
            'last_synced_at' => 'datetime',
            'last_changed_at' => 'datetime',
        ];
    }

    /**
     * Get the connection this list belongs to.
     *
     * @return BelongsTo<Connection, $this>
     */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(Connection::class);
    }

    /**
     * Get the latest distinct version of the list.
     *
     * @return BelongsTo<ListVersion, $this>
     */
    public function currentVersion(): BelongsTo
    {
        return $this->belongsTo(ListVersion::class, 'current_version_id');
    }

    /**
     * Get the distinct version that preceded the current one.
     *
     * @return BelongsTo<ListVersion, $this>
     */
    public function previousVersion(): BelongsTo
    {
        return $this->belongsTo(ListVersion::class, 'previous_version_id');
    }
}
