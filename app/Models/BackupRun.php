<?php

namespace App\Models;

use App\Enums\BackupRunStatus;
use App\Enums\BackupTrigger;
use App\Enums\MediaType;
use Carbon\CarbonInterval;
use Database\Factories\BackupRunFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One synchronization attempt for one list of a connection, whether it changed the list or not.
 *
 * Runs are kept when their snapshot is deleted, so the history stays complete.
 *
 * @property int $id
 * @property int $connection_id
 * @property MediaType $media_type
 * @property BackupTrigger $trigger
 * @property BackupRunStatus $status
 * @property int|null $snapshot_id
 * @property int $added_count
 * @property int $removed_count
 * @property int $updated_count
 * @property Carbon $started_at
 * @property Carbon|null $finished_at
 * @property string|null $error
 */
#[Fillable([
    'connection_id',
    'media_type',
    'trigger',
    'status',
    'snapshot_id',
    'added_count',
    'removed_count',
    'updated_count',
    'started_at',
    'finished_at',
    'error',
])]
class BackupRun extends Model
{
    /** @use HasFactory<BackupRunFactory> */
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
        'media_type' => 'anime',
        'status' => 'running',
        'added_count' => 0,
        'removed_count' => 0,
        'updated_count' => 0,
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
            'trigger' => BackupTrigger::class,
            'status' => BackupRunStatus::class,
            'added_count' => 'integer',
            'removed_count' => 'integer',
            'updated_count' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * Get how long the run took, in whole seconds, or null while it is still running.
     */
    public function durationInSeconds(): ?int
    {
        return $this->finished_at === null ? null : (int) $this->started_at->diffInSeconds($this->finished_at);
    }

    /**
     * Get how long the run took as short text, such as "3s" or "1m 12s", or null while it is still running.
     */
    public function durationForHumans(): ?string
    {
        $seconds = $this->durationInSeconds();

        return $seconds === null ? null : CarbonInterval::seconds($seconds)->cascade()->forHumans(short: true, parts: 2);
    }

    /**
     * Get the connection this run synchronized.
     *
     * @return BelongsTo<Connection, $this>
     */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(Connection::class);
    }

    /**
     * Get the snapshot this run produced, if it created a new version and it still exists.
     *
     * @return BelongsTo<Snapshot, $this>
     */
    public function snapshot(): BelongsTo
    {
        return $this->belongsTo(Snapshot::class);
    }
}
