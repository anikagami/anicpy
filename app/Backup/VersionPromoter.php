<?php

namespace App\Backup;

use App\Enums\BackupRunStatus;
use App\Models\BackupRun;
use App\Models\Connection;
use App\Models\ConnectionList;
use App\Models\ListEntry;
use App\Models\ListVersion;
use App\Models\Snapshot;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use LogicException;

/**
 * Makes a planned version the current one of its list of the connection, in a single database transaction.
 *
 * Everything that changes in SQLite changes together or not at all: the snapshot is indexed, the new version and
 * its entries are inserted, the version that was current becomes the previous one, the list's pointers and
 * timestamps move, the version that was previous is pruned and the run completes. If any step fails the
 * transaction is rolled back and the list keeps exactly the versions it had. The kind of list is the plan's, and the
 * lists of the connection's other kinds are never touched.
 *
 * The transaction takes SQLite's write lock before it reads, and it first checks that the list's current
 * version is still the one the plan was made against. A plan can therefore be promoted only once: a repeat, or a
 * plan made before another backup finished, is refused as stale instead of creating a second version for the same
 * content. The archive file must already be in place, so the index never points at a file that is not there.
 */
final class VersionPromoter
{
    /**
     * How many entries are inserted per statement, kept under SQLite's limit on bound variables.
     */
    private const ENTRY_CHUNK_SIZE = 80;

    /**
     * Promote the planned version and complete the run.
     *
     * @throws StaleBackupException When the list's current version is no longer the one the plan was made against.
     * @throws ArchiveException When the archive file is not on the backups disk.
     * @throws LogicException When the plan creates no version.
     */
    public function promote(Connection $connection, BackupRun $run, BackupPlan $plan, ArchiveFile $file, CarbonInterface $createdAt): Snapshot
    {
        $versionNumber = $plan->versionNumber
            ?? throw new LogicException('An unchanged list creates no version, so there is nothing to promote.');

        $listId = $connection->ensureList($plan->mediaType)->id;

        $snapshot = DB::transaction(function () use ($connection, $run, $plan, $file, $createdAt, $versionNumber, $listId): Snapshot {
            $locked = ConnectionList::query()->lockForUpdate()->findOrFail($listId);
            $current = $locked->current_version_id === null ? null : ListVersion::query()->find($locked->current_version_id);

            if (($current->version_number ?? 0) !== $versionNumber - 1) {
                throw new StaleBackupException('The list changed while this backup was running, so it was not stored. Run the backup again.');
            }

            if (! Storage::disk(ArchiveWriter::DISK)->exists($file->path)) {
                throw new ArchiveException('The snapshot file is missing, so it was not indexed.');
            }

            $summary = $plan->changes->summary();
            $snapshot = $this->indexSnapshot($connection, $plan, $file, $versionNumber, $createdAt);
            $version = $this->insertVersion($connection, $plan, $versionNumber, $createdAt);

            $previousVersionId = $locked->previous_version_id;

            $syncedAt = now();

            $locked->update([
                'previous_version_id' => $current?->id,
                'current_version_id' => $version->id,
                'last_changed_at' => $createdAt,
                'last_synced_at' => $syncedAt,
            ]);

            $connection->newQuery()->whereKey($connection->id)->update([
                'last_changed_at' => $createdAt,
                'last_synced_at' => $syncedAt,
            ]);

            if ($previousVersionId !== null) {
                ListVersion::query()->whereKey($previousVersionId)->delete();
            }

            $run->update([
                'status' => BackupRunStatus::Completed,
                'snapshot_id' => $snapshot->id,
                'added_count' => $summary['added'],
                'removed_count' => $summary['removed'],
                'updated_count' => $summary['updated'],
                'finished_at' => now(),
            ]);

            return $snapshot;
        });

        $connection->refresh();

        return $snapshot;
    }

    private function indexSnapshot(Connection $connection, BackupPlan $plan, ArchiveFile $file, int $versionNumber, CarbonInterface $createdAt): Snapshot
    {
        $snapshot = new Snapshot([
            'connection_id' => $connection->id,
            'media_type' => $plan->mediaType,
            'version_number' => $versionNumber,
            'path' => $file->path,
            'content_hash' => $plan->candidate->contentHash,
            'hash_format_version' => $plan->candidate->hashFormatVersion,
            'file_checksum' => $file->checksum,
            'size_bytes' => $file->sizeBytes,
            'entry_count' => count($plan->candidate),
            'change_summary' => $plan->changes->summary(),
        ]);
        $snapshot->forceFill(['created_at' => $createdAt])->save();

        return $snapshot;
    }

    private function insertVersion(Connection $connection, BackupPlan $plan, int $versionNumber, CarbonInterface $createdAt): ListVersion
    {
        $version = new ListVersion([
            'connection_id' => $connection->id,
            'media_type' => $plan->mediaType,
            'version_number' => $versionNumber,
            'content_hash' => $plan->candidate->contentHash,
            'hash_format_version' => $plan->candidate->hashFormatVersion,
            'entry_count' => count($plan->candidate),
            'change_summary' => $plan->changes->summary(),
        ]);
        $version->forceFill(['created_at' => $createdAt])->save();

        $rows = array_map(fn (CanonicalEntry $entry): array => [
            'list_version_id' => $version->id,
            'provider_media_id' => $entry->providerMediaId,
            'title' => $entry->title,
            'data' => json_encode($entry->fields, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'entry_hash' => $plan->candidate->hashOf($entry),
        ], $plan->candidate->entries);

        foreach (array_chunk($rows, self::ENTRY_CHUNK_SIZE) as $chunk) {
            ListEntry::query()->insert($chunk);
        }

        return $version;
    }
}
