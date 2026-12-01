<?php

namespace App\Backup;

use App\Enums\MediaType;
use App\Models\Connection;
use App\Models\ConnectionList;
use App\Models\Snapshot;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Deletes snapshots, one at a time on request or in bulk by a connection's retention.
 *
 * A snapshot is its index row and its archive file, and they go in that order: the row first, in a transaction, and
 * the file after it has committed. The order matters because recovery removes any archive file no snapshot indexes.
 * If the file cannot be removed the snapshot is already gone from the index, and recovery finishes the job the next
 * time the account is backed up. The reverse order could leave an index row pointing at a file that is not there.
 *
 * Everything runs while holding the connection's backup lock, so a deletion never overlaps a backup or a recovery of
 * the same account, and accounts do not block each other.
 *
 * Only the index and the files are touched. The sync history keeps every run, its snapshot link just goes empty, and
 * each list's two working versions stay in SQLite whole, so the current and previous lists remain browsable and
 * comparable whatever is deleted here.
 *
 * Retention is a connection's two optional limits, and they apply to each of its lists on its own, so that a list that
 * changes often never pushes out the snapshots of one that changes rarely. A snapshot beyond the latest N of its list,
 * or older than D days, is pruned, so with both set it goes once it falls outside either. With neither set nothing is
 * ever pruned. The snapshots of the current and previous versions of each list are never pruned, so the archive
 * always holds what the application is working from.
 */
final class SnapshotPruner
{
    public function __construct(private readonly BackupLock $locks) {}

    /**
     * Delete one snapshot: its index row and then its file.
     *
     * @throws BackupInProgressException When a backup of the snapshot's connection is running. Nothing is deleted.
     */
    public function delete(Snapshot $snapshot): void
    {
        $this->whileLocked($snapshot->connection, function () use ($snapshot): void {
            $this->remove($snapshot);
        });
    }

    /**
     * Delete the snapshots a connection's retention no longer keeps.
     *
     * @param  MediaType|null  $type  The one kind of list to prune, or null for every list of the connection.
     * @return int The number of snapshots deleted.
     *
     * @throws BackupInProgressException When a backup of the connection is running. Nothing is deleted.
     */
    public function prune(Connection $connection, ?MediaType $type = null): int
    {
        return $this->whileLocked($connection, fn (): int => $this->pruneWhileLocked($connection, $type));
    }

    /**
     * Delete what a connection's retention no longer keeps, for a caller that already holds its backup lock.
     *
     * @return int The number of snapshots deleted.
     */
    public function pruneWhileLocked(Connection $connection, ?MediaType $type = null): int
    {
        $expired = $this->expired($connection, $type);

        $expired->each($this->remove(...));

        return $expired->count();
    }

    /**
     * Get the snapshots a connection's retention would delete now, oldest first within each list.
     *
     * @param  MediaType|null  $type  The one kind of list to look at, or null for every list of the connection.
     * @return Collection<int, Snapshot>
     */
    public function expired(Connection $connection, ?MediaType $type = null): Collection
    {
        $keepLast = $connection->retention_keep_last;
        $maxAgeDays = $connection->retention_max_age_days;

        if ($keepLast === null && $maxAgeDays === null) {
            return new Collection;
        }

        $cutoff = $maxAgeDays === null ? null : now()->subDays($maxAgeDays);

        return $connection->lists()
            ->with(['currentVersion', 'previousVersion'])
            ->when($type !== null, fn ($query) => $query->where('media_type', $type))
            ->get()
            ->flatMap(fn (ConnectionList $list): Collection => $this->expiredOfList($list, $keepLast, $cutoff))
            ->values();
    }

    /**
     * Get the snapshots of one list that fall outside the retention, oldest first.
     *
     * @return Collection<int, Snapshot>
     */
    private function expiredOfList(ConnectionList $list, ?int $keepLast, ?CarbonInterface $cutoff): Collection
    {
        $working = array_filter([$list->currentVersion?->version_number, $list->previousVersion?->version_number]);

        return Snapshot::query()
            ->where('connection_id', $list->connection_id)
            ->where('media_type', $list->media_type)
            ->orderByDesc('version_number')
            ->get()
            ->filter(fn (Snapshot $snapshot, int $position): bool => ! in_array($snapshot->version_number, $working, true)
                && (($keepLast !== null && $position >= $keepLast) || ($cutoff !== null && $snapshot->created_at->lessThan($cutoff))))
            ->sortBy('version_number')
            ->values();
    }

    /**
     * Remove the index row, then the file. A file that cannot be removed is reported and left to recovery.
     */
    private function remove(Snapshot $snapshot): void
    {
        $path = $snapshot->path;

        DB::transaction(fn () => Snapshot::query()->whereKey($snapshot->id)->delete());

        try {
            Storage::disk(ArchiveWriter::DISK)->delete($path);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     *
     * @throws BackupInProgressException
     */
    private function whileLocked(Connection $connection, Closure $callback): mixed
    {
        $result = $this->locks->for($connection)->get(fn (): array => ['value' => $callback()]);

        return is_array($result)
            ? $result['value']
            : throw new BackupInProgressException('A backup of this account is running. Try again when it has finished.');
    }
}
