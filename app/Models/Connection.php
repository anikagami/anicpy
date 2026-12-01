<?php

namespace App\Models;

use App\Enums\BackupSchedule;
use App\Enums\ConnectionStatus;
use App\Enums\MediaType;
use Database\Factories\ConnectionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Lang;

/**
 * One authorized provider account with its own schedule, credentials and archive.
 *
 * The account keeps one list for each kind of media it backs up (see ConnectionList), and the schedule, the retention
 * and the credentials are shared by all of them. The times of its last sync and its last change are the latest of any
 * of its lists.
 *
 * @property int $id
 * @property string $uuid
 * @property string $provider
 * @property string $provider_user_id
 * @property string $username
 * @property string|null $display_name
 * @property ConnectionStatus $status
 * @property BackupSchedule $schedule
 * @property string $schedule_time
 * @property string|null $schedule_timezone
 * @property int|null $retention_keep_last
 * @property int|null $retention_max_age_days
 * @property Carbon|null $next_backup_at
 * @property Carbon|null $last_synced_at
 * @property Carbon|null $last_changed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'provider',
    'provider_user_id',
    'username',
    'display_name',
    'status',
    'schedule',
    'schedule_time',
    'schedule_timezone',
    'retention_keep_last',
    'retention_max_age_days',
    'next_backup_at',
    'last_synced_at',
    'last_changed_at',
])]
class Connection extends Model
{
    /** @use HasFactory<ConnectionFactory> */
    use HasFactory, HasUuids;

    /**
     * The model's default attribute values.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'connected',
        'schedule' => 'weekly',
    ];

    /**
     * Give every connection the list of anime it has always had, so that it is backed up from the start.
     */
    protected static function booted(): void
    {
        static::created(function (Connection $connection): void {
            $connection->lists()->firstOrCreate(['media_type' => MediaType::Anime]);
        });
    }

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
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'status' => ConnectionStatus::class,
            'schedule' => BackupSchedule::class,
            'retention_keep_last' => 'integer',
            'retention_max_age_days' => 'integer',
            'next_backup_at' => 'datetime',
            'last_synced_at' => 'datetime',
            'last_changed_at' => 'datetime',
        ];
    }

    /**
     * Limit the query to accounts that are authorized and may be contacted.
     *
     * @param  Builder<Connection>  $query
     */
    #[Scope]
    protected function connected(Builder $query): void
    {
        $query->where('status', ConnectionStatus::Connected);
    }

    /**
     * Limit the query to accounts that were not disconnected, which includes the ones that need to be reauthorized.
     *
     * @param  Builder<Connection>  $query
     */
    #[Scope]
    protected function notDisconnected(Builder $query): void
    {
        $query->where('status', '!=', ConnectionStatus::Disconnected);
    }

    /**
     * Determine whether the account is authorized and may be contacted, which no backup request is made without.
     */
    public function isConnected(): bool
    {
        return $this->status === ConnectionStatus::Connected;
    }

    /**
     * Describe how long this connection keeps its snapshots, in words.
     */
    public function retentionSummary(): string
    {
        $parts = array_filter([
            $this->retention_keep_last === null ? null : Lang::string('Keeps the latest :count', ['count' => $this->retention_keep_last]),
            $this->retention_max_age_days === null ? null : Lang::string('Deletes after :days days', ['days' => $this->retention_max_age_days]),
        ]);

        return $parts === [] ? __('Keeps every snapshot') : implode(' · ', $parts);
    }

    /**
     * Get the configuration shared by every connection of this provider, if the provider has one.
     *
     * @return BelongsTo<ProviderConfiguration, $this>
     */
    public function providerConfiguration(): BelongsTo
    {
        return $this->belongsTo(ProviderConfiguration::class, 'provider', 'provider');
    }

    /**
     * Get the credentials used to reach the provider, absent after a disconnect.
     *
     * @return HasOne<Credential, $this>
     */
    public function credential(): HasOne
    {
        return $this->hasOne(Credential::class);
    }

    /**
     * Get the working list versions kept for this connection.
     *
     * @return HasMany<ListVersion, $this>
     */
    public function versions(): HasMany
    {
        return $this->hasMany(ListVersion::class);
    }

    /**
     * Get the lists this connection keeps, one for each kind of media it has ever backed up.
     *
     * @return HasMany<ConnectionList, $this>
     */
    public function lists(): HasMany
    {
        return $this->hasMany(ConnectionList::class)->orderBy('id');
    }

    /**
     * Get the list of a kind of media, or null when the connection never had one.
     *
     * It is read from the lists that are loaded, so load them for lists of connections. A list that is not
     * enabled is still returned, because what it stored stays.
     */
    public function findList(MediaType $type = MediaType::Anime): ?ConnectionList
    {
        return $this->lists->firstWhere('media_type', $type);
    }

    /**
     * Get the list of a kind of media, creating it when the connection never had one.
     */
    public function ensureList(MediaType $type = MediaType::Anime): ConnectionList
    {
        $list = $this->lists()->firstOrCreate(['media_type' => $type]);

        $this->unsetRelation('lists');

        return $list;
    }

    /**
     * Get the kinds of media this connection backs up, in the order the lists were first kept.
     *
     * @return list<MediaType>
     */
    public function enabledMediaTypes(): array
    {
        return array_values(
            $this->lists
                ->filter(fn (ConnectionList $list): bool => $list->enabled)
                ->map(fn (ConnectionList $list): MediaType => $list->media_type)
                ->all(),
        );
    }

    /**
     * Determine whether the connection backs up the given kind of media.
     */
    public function backsUp(MediaType $type): bool
    {
        return in_array($type, $this->enabledMediaTypes(), true);
    }

    /**
     * Get the archived snapshots indexed for this connection.
     *
     * @return HasMany<Snapshot, $this>
     */
    public function snapshots(): HasMany
    {
        return $this->hasMany(Snapshot::class);
    }

    /**
     * Get the synchronization history of this connection.
     *
     * @return HasMany<BackupRun, $this>
     */
    public function backupRuns(): HasMany
    {
        return $this->hasMany(BackupRun::class);
    }

    /**
     * Get the most recent synchronization attempt of each kind of list, which shows whether every list is backing up
     * as it should.
     *
     * @return HasMany<BackupRun, $this>
     */
    public function latestRuns(): HasMany
    {
        return $this->hasMany(BackupRun::class)->whereIn('backup_runs.id', function ($query): void {
            $query->selectRaw('max(latest.id)')
                ->from('backup_runs as latest')
                ->whereColumn('latest.connection_id', 'backup_runs.connection_id')
                ->groupBy('latest.media_type');
        });
    }
}
