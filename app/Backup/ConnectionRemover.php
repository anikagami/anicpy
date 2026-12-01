<?php

namespace App\Backup;

use App\Models\BackupRun;
use App\Models\Connection;
use App\Models\Snapshot;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Deletes a connection and everything that was stored for it.
 *
 * That is its credentials, its saved lists and their entries, its snapshots, its run history and the archive files of
 * its directory on the backups disk, including leftovers that no snapshot indexes. Nothing of it can be recovered, and
 * the provider is not contacted: the authorization on the provider's side is not revoked.
 *
 * The rows go first, in one transaction, and the files after it has committed, the same order a single snapshot is
 * deleted in (see SnapshotPruner). So a failure never leaves an index that points at files that are gone: either the
 * account is still there whole, or it is gone and at worst some of its files are left on the disk.
 *
 * It runs while holding the connection's backup lock, so it never overlaps a backup or a recovery of the same account.
 * A backup that is queued but has not started finds the account missing and does nothing.
 */
final class ConnectionRemover
{
    public function __construct(
        private readonly BackupLock $locks,
        private readonly ArchiveBuilder $archives,
    ) {}

    /**
     * Delete the connection and everything stored for it.
     *
     * @return bool Whether every file of the connection was deleted. When it was not, the failure is reported and
     *              what is left sits in the connection's directory on the backups disk.
     *
     * @throws BackupInProgressException When a backup of the connection is running. Nothing is deleted.
     * @throws ArchiveException When the connection's provider cannot name a directory. Nothing is deleted.
     */
    public function remove(Connection $connection): bool
    {
        $directory = $this->archives->directory($connection);

        $outcome = $this->locks->for($connection)->get(function () use ($connection, $directory): array {
            DB::transaction(function () use ($connection): void {
                BackupRun::query()->whereBelongsTo($connection)->delete();
                Snapshot::query()->whereBelongsTo($connection)->delete();
                $connection->delete();
            });

            return ['filesDeleted' => $this->deleteFiles($directory)];
        });

        return is_array($outcome)
            ? $outcome['filesDeleted']
            : throw new BackupInProgressException('A backup of this account is running. Try again when it has finished.');
    }

    private function deleteFiles(string $directory): bool
    {
        try {
            Storage::disk(ArchiveWriter::DISK)->deleteDirectory($directory);

            return true;
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }
}
