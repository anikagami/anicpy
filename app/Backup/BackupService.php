<?php

namespace App\Backup;

use App\Enums\BackupTrigger;
use App\Enums\ConnectionStatus;
use App\Enums\MediaType;
use App\Events\BackupFinished;
use App\Integrations\Contracts\CredentialSupplier;
use App\Integrations\Exceptions\ProviderException;
use App\Integrations\Exceptions\ReauthorizationRequiredException;
use App\Integrations\ProviderRegistry;
use App\Models\BackupRun;
use App\Models\Connection;
use App\Models\Snapshot;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Backs up one list of a connection, its anime or its manga: retrieves the complete list, decides whether it changed,
 * and if so archives and stores it. Each kind of list is backed up on its own, with its own versions and snapshots, so
 * the work is the same whichever kind it is and only what is asked of the provider and where it is stored differ.
 *
 * Every attempt is recorded as a run, and a run ends in exactly one of two ways. It completes, having either found
 * the list unchanged or stored a new version, or it fails, having changed nothing: the versions, snapshots and
 * archive files that were committed before are left exactly as they were, and the last successful sync does not
 * move. A failure at any stage is recorded with a message that is safe to show, never with the exception's own text.
 *
 * Retrieval and credential errors, archive errors and a stale plan carry messages written to be shown. Anything else
 * (a database error, a bug) is reported to the application log and recorded as a generic failure, because such text
 * can contain paths, queries or data.
 *
 * The archive file is written before the database transaction, so a failed transaction leaves a complete file that
 * nothing indexes. This run knows it wrote that file, so it removes it, or says in the run's error that one remains
 * for recovery to clean up.
 *
 * Once a backup has succeeded, still holding the connection's lock, the connection's retention is applied: snapshots
 * beyond the latest N or older than D days are deleted, if either is set. That is done after a backup that found
 * nothing new as well, since a snapshot also ages while the list stays the same.
 */
final class BackupService
{
    public function __construct(
        private readonly ProviderRegistry $providers,
        private readonly CredentialSupplier $credentials,
        private readonly BackupPlanner $planner,
        private readonly ArchiveBuilder $archives,
        private readonly ArchiveWriter $writer,
        private readonly VersionPromoter $promoter,
        private readonly RunRecorder $runs,
        private readonly BackupLock $locks,
        private readonly BackupRecovery $recovery,
        private readonly SnapshotPruner $pruner,
    ) {}

    /**
     * Back up one kind of list of the connection and return the run that records the attempt.
     *
     * Backups of one connection run one at a time, whatever kind of list they are of and whoever asks for them. The backup lock is taken before anything
     * is recorded, and the connection is recovered under it, so that whatever an earlier backup left behind is
     * cleaned up before this one starts and can never be mistaken for this one's work.
     *
     * @throws BackupInProgressException When a backup of the connection is already running. Nothing is recorded.
     */
    public function run(Connection $connection, BackupTrigger $trigger, MediaType $type = MediaType::Anime): BackupRun
    {
        $run = $this->locks->for($connection)->get(function () use ($connection, $trigger, $type): BackupRun {
            $this->recover($connection);

            return $this->runLocked($connection, $trigger, $type);
        });

        if (! $run instanceof BackupRun) {
            throw new BackupInProgressException('Another backup of this account is already running.');
        }

        $this->announce($connection, $run);

        return $run;
    }

    /**
     * Say that the attempt ended. Whatever responds to it is never a reason to fail a backup that already ended.
     */
    private function announce(Connection $connection, BackupRun $run): void
    {
        try {
            BackupFinished::dispatch($connection, $run);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * Clean up after earlier backups. Failing to is no reason to refuse this one: it is reported and the backup goes on.
     */
    private function recover(Connection $connection): void
    {
        try {
            $this->recovery->recoverWhileLocked($connection);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function runLocked(Connection $connection, BackupTrigger $trigger, MediaType $type): BackupRun
    {
        $run = $this->runs->start($connection, $trigger, $type);
        $unindexed = null;

        try {
            $connection->refresh();

            $provider = $this->providers->retrieval($connection->provider);

            if (! $provider->capabilities()->supportsMediaType($type)) {
                throw new ProviderException("{$provider->name()} does not supply a list of {$type->value}.");
            }

            $list = $provider->fetchList($this->credentials->usableCredentials($connection), $type);
            $plan = $this->planner->plan($connection, $list, $type);

            if (! $plan->createsVersion()) {
                $this->runs->completeUnchanged($connection, $run);
                $this->applyRetention($connection);

                return $run->refresh();
            }

            $createdAt = now();
            $file = $this->archives->build($connection, $plan, $createdAt);

            $this->writer->write($file);
            $unindexed = $file;

            $this->promoter->promote($connection, $run, $plan, $file, $createdAt);
            $this->applyRetention($connection);
        } catch (Throwable $exception) {
            $message = $this->failureMessage($exception);

            if ($unindexed !== null && ! $this->discardUnindexed($unindexed)) {
                $message .= ' A snapshot file that was not stored remains in the archive and will be removed by recovery.';
            }

            if ($exception instanceof ReauthorizationRequiredException) {
                $this->requireReauthorization($connection);
            }

            $this->runs->fail($run, $message);
        }

        return $run->refresh();
    }

    /**
     * Delete the snapshots the connection's retention no longer keeps, after a backup that succeeded.
     *
     * A backup that has completed is never turned into a failure by clean-up: if pruning fails, it is reported and
     * the next backup tries again. With no retention set this does nothing.
     */
    private function applyRetention(Connection $connection): void
    {
        try {
            $this->pruner->pruneWhileLocked($connection);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * Get the text recorded for a failure.
     */
    private function failureMessage(Throwable $exception): string
    {
        if ($exception instanceof ProviderException || $exception instanceof StaleBackupException) {
            return $exception->getMessage();
        }

        report($exception);

        return $exception instanceof ArchiveException
            ? $exception->getMessage()
            : 'The backup failed unexpectedly. The details are in the application log.';
    }

    /**
     * Remove an archive file that this run wrote and no snapshot indexes, and report whether it is gone.
     */
    private function discardUnindexed(ArchiveFile $file): bool
    {
        try {
            if (Snapshot::query()->where('path', $file->path)->exists()) {
                return true;
            }

            $disk = Storage::disk(ArchiveWriter::DISK);
            $disk->delete($file->path);

            return ! $disk->exists($file->path);
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }

    /**
     * Flag a connected account as needing a fresh authorization, so that nothing keeps trying credentials the
     * provider has rejected. An account that is already flagged or disconnected stays as it is.
     */
    private function requireReauthorization(Connection $connection): void
    {
        Connection::query()
            ->whereKey($connection->id)
            ->where('status', ConnectionStatus::Connected)
            ->update(['status' => ConnectionStatus::ReauthorizationRequired]);

        $connection->refresh();
    }
}
