<?php

namespace App\Events;

use App\Models\BackupRun;
use App\Models\Connection;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A backup attempt of an account ended, whether it completed or failed.
 *
 * It is dispatched once the attempt's backup lock is released, so what responds to it never holds up another backup.
 */
class BackupFinished
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly Connection $connection,
        public readonly BackupRun $run,
    ) {}
}
