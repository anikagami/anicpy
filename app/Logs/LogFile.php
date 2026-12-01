<?php

namespace App\Logs;

use Carbon\CarbonImmutable;

/**
 * A log file in the logs folder.
 */
final readonly class LogFile
{
    /**
     * @param  string  $name  The file name, which is also its path on the logs disk.
     * @param  int  $sizeBytes  The size of the file.
     * @param  CarbonImmutable  $modifiedAt  When the file was last written to.
     */
    public function __construct(
        public string $name,
        public int $sizeBytes,
        public CarbonImmutable $modifiedAt,
    ) {}
}
