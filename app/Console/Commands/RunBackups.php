<?php

namespace App\Console\Commands;

use App\Backup\BackupQueue;
use App\Backup\DueBackupDispatcher;
use App\Backup\ManualBackupLimit;
use App\Enums\BackupTrigger;
use App\Enums\ConnectionStatus;
use App\Models\Connection;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('backup:run {--connection= : Back up only the connection with this UUID} {--due : Back up only the connections whose scheduled backup is due}')]
#[Description('Queue backups for connected accounts, for one account or for those that are due')]
class RunBackups extends Command
{
    /**
     * Execute the console command.
     *
     * The command only queues work, exactly as the dashboard and the scheduler do: the queue worker runs every backup
     * through RunBackup, so a backup follows the same rules, and takes the same per-connection lock, whoever asked
     * for it. Without options every connected account is queued. A backup requested by hand is recorded as manual,
     * and an account is backed up by hand at most once every 24 hours, or every 5 minutes after a failed backup: a single
     * account that is too soon is refused,
     * and when every account is queued the ones that are too soon are skipped.
     */
    public function handle(DueBackupDispatcher $due, ManualBackupLimit $limit, BackupQueue $queue): int
    {
        $uuid = $this->option('connection');

        if ($this->option('due') && $uuid !== null) {
            $this->components->error('Choose either --due or --connection, not both.');

            return self::FAILURE;
        }

        if ($this->option('due')) {
            return $this->queueDue($due);
        }

        if ($uuid !== null) {
            return $this->queueOne((string) $uuid, $limit, $queue);
        }

        return $this->queueAll($limit, $queue);
    }

    private function queueDue(DueBackupDispatcher $due): int
    {
        $queued = $due->dispatchDue();

        $this->components->info($this->summary($queued, 'due '));

        return self::SUCCESS;
    }

    private function queueOne(string $uuid, ManualBackupLimit $limit, BackupQueue $queue): int
    {
        $connection = Connection::query()->where('uuid', $uuid)->first();

        if ($connection === null) {
            $this->components->error("There is no connection with the UUID {$uuid}.");

            return self::FAILURE;
        }

        if (! $connection->isConnected()) {
            $this->components->error("{$connection->username} cannot be backed up: the account is {$this->describeStatus($connection)}.");

            return self::FAILURE;
        }

        $refusal = $limit->refusal($connection, $connection->username);

        if ($refusal !== null) {
            $this->components->error($refusal);

            return self::FAILURE;
        }

        $queue->dispatch($connection, BackupTrigger::Manual, limited: true);

        $this->components->info("Queued a backup of {$connection->username}.");

        return self::SUCCESS;
    }

    private function queueAll(ManualBackupLimit $limit, BackupQueue $queue): int
    {
        $queued = 0;
        $skipped = 0;

        foreach (Connection::query()->connected()->lazyById() as $connection) {
            if ($limit->availableAt($connection) !== null) {
                $skipped++;

                continue;
            }

            $queued += $queue->dispatch($connection, BackupTrigger::Manual, limited: true);
        }

        $this->components->info($this->summary($queued));

        if ($skipped > 0) {
            $this->components->warn(sprintf(
                'Skipped %d account%s: backed up less than %d hours ago, or the last backup failed less than %d minutes ago.',
                $skipped,
                $skipped === 1 ? '' : 's',
                ManualBackupLimit::HOURS,
                ManualBackupLimit::MINUTES_AFTER_FAILURE,
            ));
        }

        return self::SUCCESS;
    }

    private function summary(int $queued, string $kind = ''): string
    {
        return $queued === 0
            ? "No {$kind}backups to queue."
            : sprintf('Queued %d %sbackup%s.', $queued, $kind, $queued === 1 ? '' : 's');
    }

    private function describeStatus(Connection $connection): string
    {
        return $connection->status === ConnectionStatus::Disconnected ? 'disconnected' : 'waiting to be authorized again';
    }
}
