<?php

namespace App\Backup;

use App\Enums\MediaType;
use App\Models\Connection;
use App\Models\Snapshot;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Cleans up after a backup that died, so that the next one starts from a consistent state.
 *
 * A backup can stop anywhere: after it started a run, while it wrote a temporary file, or after it renamed the
 * archive file but before the database transaction committed. Three kinds of leftover result, and all three are
 * found per connection, in the directory of every kind of list it keeps:
 *
 * - a run still marked as running, which is failed as interrupted;
 * - a temporary file, which is removed because it was never a complete archive;
 * - an archive file that no snapshot indexes, which is removed because the version it holds was never committed.
 *   The next backup recreates that version from the provider. A file that a snapshot indexes is never touched,
 *   and neither is anything that is not a temporary file or a correctly named archive.
 *
 * Recovery only ever runs while holding the connection's backup lock. That lock is what coordinates it with writers:
 * a writer holds it for its whole run, so while recovery holds it no writer is active, and every leftover belongs to
 * one that is gone. Recovery of a connection whose lock is held is skipped, never forced, because what looks like
 * a leftover may be the file an active backup is about to index.
 */
final class BackupRecovery
{
    /**
     * A finished archive's path inside its list's directory: year, month, UTC time and version.
     */
    private const ARCHIVE_PATTERN = '#^\d{4}/\d{2}/\d{8}T\d{6}Z-v\d{4,}\.json\.gz$#';

    public function __construct(
        private readonly BackupLock $locks,
        private readonly ArchiveBuilder $archives,
        private readonly RunRecorder $runs,
    ) {}

    /**
     * Recover a connection, unless a backup of it is running.
     *
     * @return RecoveryReport|null What was cleaned up, or null when the connection's lock is held and nothing was touched.
     */
    public function recover(Connection $connection): ?RecoveryReport
    {
        $report = $this->locks->for($connection)->get(fn (): RecoveryReport => $this->recoverWhileLocked($connection));

        return $report instanceof RecoveryReport ? $report : null;
    }

    /**
     * Recover a connection whose backup lock the caller already holds.
     */
    public function recoverWhileLocked(Connection $connection): RecoveryReport
    {
        $interruptedRuns = $this->runs->failInterrupted($connection);
        [$temporaryFiles, $unindexedFiles] = $this->removeLeftoverFiles($connection);

        return new RecoveryReport($interruptedRuns, $temporaryFiles, $unindexedFiles);
    }

    /**
     * @return array{int, int} The temporary files and the unindexed archive files removed.
     */
    private function removeLeftoverFiles(Connection $connection): array
    {
        $disk = Storage::disk(ArchiveWriter::DISK);
        $temporaryFiles = 0;
        $unindexedFiles = 0;

        foreach (MediaType::cases() as $type) {
            $directory = $this->archives->listDirectory($connection, $type);
            $indexed = array_flip(Snapshot::query()->whereBelongsTo($connection)->where('media_type', $type)->pluck('path')->all());

            foreach ($disk->allFiles($directory) as $path) {
                $relative = substr($path, strlen($directory) + 1);

                if ($this->isTemporaryFile($relative)) {
                    $temporaryFiles += $this->remove($path) ? 1 : 0;
                } elseif (preg_match(self::ARCHIVE_PATTERN, $relative) === 1 && ! isset($indexed[$path])) {
                    $unindexedFiles += $this->remove($path) ? 1 : 0;
                }
            }
        }

        return [$temporaryFiles, $unindexedFiles];
    }

    private function isTemporaryFile(string $relativePath): bool
    {
        return str_starts_with($relativePath, ArchiveBuilder::TEMPORARY_DIRECTORY.'/') && str_ends_with($relativePath, '.part');
    }

    private function remove(string $path): bool
    {
        try {
            return Storage::disk(ArchiveWriter::DISK)->delete($path);
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }
}
