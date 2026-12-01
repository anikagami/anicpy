<?php

namespace App\Backup;

use App\Integrations\Anica\AnicaSettings;
use App\Models\Connection;
use App\Models\DeviceAuthorization;
use App\Models\ProviderConfiguration;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Deletes everything the installation stored, so that it starts again as if it was new.
 *
 * That is every connection with what was stored for it (see ConnectionRemover), the pairings in progress, the apps
 * saved for the providers that need one (their client IDs and secrets), and whatever is left on the backups disk. The
 * backup and display settings go back to their defaults.
 *
 * Anica's shared configuration stays, because it is not entered by the administrator: its pinned client ID is written
 * by a migration and nothing could put it back. The scheduler's heartbeat stays too, because it is not a setting
 * but a record that the scheduler is running, and the status would call it stopped until the next minute. The
 * administrator's login is not touched.
 *
 * Nothing of it can be recovered, and no provider is contacted: the authorizations on the providers' side are not
 * revoked.
 */
final class DataEraser
{
    public function __construct(
        private readonly ConnectionRemover $remover,
        private readonly BackupSettings $backupSettings,
        private readonly DisplaySettings $displaySettings,
    ) {}

    /**
     * Delete everything.
     *
     * A connection whose backup is running stops the deletion there. The connections before it are gone, and the rest
     * of what is stored is kept, settings included, so deleting again finishes the job.
     *
     * @return bool Whether every file was deleted. When it was not, the failure is reported and what is left sits on
     *              the backups disk.
     *
     * @throws BackupInProgressException When a backup is running, with a message that names the connection.
     * @throws ArchiveException When a connection's provider cannot name a directory.
     */
    public function erase(): bool
    {
        $filesDeleted = true;

        foreach (Connection::query()->orderBy('id')->get() as $connection) {
            try {
                $filesDeleted = $this->remover->remove($connection) && $filesDeleted;
            } catch (BackupInProgressException $exception) {
                throw new BackupInProgressException(
                    __('A backup of :account is running, so nothing more was deleted. Try again when it has finished.', ['account' => $connection->display_name ?? $connection->username]),
                    previous: $exception,
                );
            }
        }

        DeviceAuthorization::query()->delete();
        ProviderConfiguration::query()->where('provider', '!=', AnicaSettings::PROVIDER)->delete();
        $this->backupSettings->reset();
        $this->displaySettings->reset();

        return $this->deleteLeftovers() && $filesDeleted;
    }

    /**
     * Delete what no connection owns any more from the backups disk, such as the files an earlier deletion could not
     * remove.
     */
    private function deleteLeftovers(): bool
    {
        try {
            $disk = Storage::disk(ArchiveWriter::DISK);

            foreach ($disk->directories() as $directory) {
                $disk->deleteDirectory($directory);
            }

            return true;
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }
}
