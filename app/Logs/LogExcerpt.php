<?php

namespace App\Logs;

/**
 * The entries of a log file that were asked for, newest first.
 */
final readonly class LogExcerpt
{
    /**
     * @param  list<LogEntry>  $entries  The entries that match, up to the number asked for.
     * @param  bool  $hasMore  Whether more entries match than the ones listed.
     * @param  bool  $partial  Whether the file was too large to be read in full, so that only its end was searched.
     */
    public function __construct(
        public array $entries,
        public bool $hasMore,
        public bool $partial,
    ) {}
}
