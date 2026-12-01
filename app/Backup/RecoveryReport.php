<?php

namespace App\Backup;

/**
 * What recovery cleaned up for one or more connections.
 */
final readonly class RecoveryReport
{
    /**
     * @param  int  $interruptedRuns  Runs that were left running by a backup that never finished, now failed.
     * @param  int  $temporaryFiles  Temporary files of writes that never completed, now removed.
     * @param  int  $unindexedFiles  Archive files that no snapshot indexes, now removed.
     */
    public function __construct(
        public int $interruptedRuns = 0,
        public int $temporaryFiles = 0,
        public int $unindexedFiles = 0,
    ) {}

    /**
     * Determine whether there was nothing to clean up.
     */
    public function isEmpty(): bool
    {
        return $this->interruptedRuns === 0 && $this->temporaryFiles === 0 && $this->unindexedFiles === 0;
    }

    /**
     * Combine this report with another.
     */
    public function plus(self $other): self
    {
        return new self(
            $this->interruptedRuns + $other->interruptedRuns,
            $this->temporaryFiles + $other->temporaryFiles,
            $this->unindexedFiles + $other->unindexedFiles,
        );
    }
}
