<?php

namespace App\Backup;

use App\Enums\BackupRunStatus;
use App\Enums\ConnectionStatus;
use App\Models\BackupRun;
use App\Models\Connection;

/**
 * How well a connection is backing up, in words and a badge color, with what the administrator can do about it.
 *
 * Health follows the account's authorization first, because nothing can back up without it, and then the most recent
 * synchronization attempt of each of its lists, so that a list that keeps failing is never hidden by another that
 * succeeds. An earlier failure that a later run of the same list recovered from is not shown.
 */
final readonly class ConnectionHealth
{
    /**
     * How long a run may stay marked as running before it is taken to have died with its worker, in minutes.
     *
     * A queued backup is stopped well before this, so a run that is older was never finished and is cleaned up
     * the next time the connection is backed up. Until then it says nothing about the account's health.
     */
    public const RUNNING_GRACE_MINUTES = 15;

    public function __construct(
        public string $label,
        public string $color,
        public bool $needsAttention = false,
        public ?string $detail = null,
    ) {}

    /**
     * Assess a connection from its status and the most recent run of each of its lists.
     *
     * The latest runs are read from the `latestRuns` relation, so load it for lists of connections.
     */
    public static function of(Connection $connection): self
    {
        $runs = $connection->latestRuns;
        $run = $runs->where('status', BackupRunStatus::Failed)->sortByDesc('started_at')->first();
        $isRunning = $runs->contains(fn (BackupRun $latest): bool => $latest->status === BackupRunStatus::Running
            && $latest->started_at->greaterThan(now()->subMinutes(self::RUNNING_GRACE_MINUTES)));

        return match (true) {
            $connection->status === ConnectionStatus::ReauthorizationRequired => new self(
                __('Needs reauthorization'),
                'amber',
                true,
                __('The provider no longer accepts this account\'s authorization. Reconnect the account to resume backups. Backups already stored are kept.'),
            ),
            $connection->status === ConnectionStatus::Disconnected => new self(
                __('Disconnected'),
                'zinc',
                false,
                __('Backups are stopped. Reconnect the account to resume them. Backups already stored are kept.'),
            ),
            $run !== null => new self(
                __('Last backup failed'),
                'red',
                true,
                self::failure($run, $runs->count() > 1),
            ),
            $isRunning => new self(__('Backing up'), 'blue'),
            $connection->last_synced_at === null => new self(__('Waiting for first backup'), 'zinc'),
            default => new self(__('Healthy'), 'green'),
        };
    }

    /**
     * Get what is shown of a failed run: its error, which says which list failed when the account has more than one.
     */
    private static function failure(BackupRun $run, bool $namesList): string
    {
        $error = $run->error ?? __('The backup failed.');

        return $namesList ? __(':list: :error', ['list' => $run->media_type->label(), 'error' => $error]) : $error;
    }
}
