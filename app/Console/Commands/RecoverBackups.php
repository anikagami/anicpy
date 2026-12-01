<?php

namespace App\Console\Commands;

use App\Backup\BackupRecovery;
use App\Backup\RecoveryReport;
use App\Models\Connection;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('backup:recover')]
#[Description('Clean up after backups that were interrupted, for example by a restart')]
class RecoverBackups extends Command
{
    /**
     * Execute the console command.
     *
     * Every connection is recovered, whatever its status, because a disconnected account can still hold leftovers.
     * A connection with a backup running is skipped, never forced.
     */
    public function handle(BackupRecovery $recovery): int
    {
        $total = new RecoveryReport;
        $skipped = 0;
        $failed = 0;

        foreach (Connection::query()->lazyById() as $connection) {
            try {
                $report = $recovery->recover($connection);
            } catch (Throwable $exception) {
                report($exception);
                $failed++;

                continue;
            }

            if ($report === null) {
                $skipped++;
            } else {
                $total = $total->plus($report);
            }
        }

        $this->components->info(sprintf(
            'Failed %d interrupted %s, removed %d temporary %s and %d unindexed archive %s.',
            $total->interruptedRuns,
            $total->interruptedRuns === 1 ? 'run' : 'runs',
            $total->temporaryFiles,
            $total->temporaryFiles === 1 ? 'file' : 'files',
            $total->unindexedFiles,
            $total->unindexedFiles === 1 ? 'file' : 'files',
        ));

        if ($skipped > 0) {
            $this->components->warn("Skipped {$skipped} with a backup running.");
        }

        if ($failed > 0) {
            $this->components->error("Could not recover {$failed}. The details are in the application log.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
