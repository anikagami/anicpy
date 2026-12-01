<?php

namespace App\Logs;

use App\Enums\LogLevel;

/**
 * One entry of a log file, split into what is shown at a glance and what is shown on request.
 */
final readonly class LogEntry
{
    /**
     * @param  string  $time  The time the entry was written, as the file spells it.
     * @param  string  $environment  The environment that wrote the entry, such as production.
     * @param  string  $summary  The first line of the entry, shortened when it is very long.
     * @param  string|null  $details  The rest of the entry, such as the context and a stack trace, or null when the
     *                                summary is the whole entry. When the summary was shortened, this is the whole
     *                                entry.
     */
    public function __construct(
        public string $time,
        public string $environment,
        public LogLevel $level,
        public string $summary,
        public ?string $details,
    ) {}
}
