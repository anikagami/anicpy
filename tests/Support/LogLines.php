<?php

namespace Tests\Support;

use App\Logs\LogReader;

/**
 * Builds the text of log files for tests, in the form the application writes it.
 */
class LogLines
{
    /**
     * Get one log entry, ending with a line break. The details, such as a stack trace, follow the first line.
     */
    public static function entry(string $level, string $message, string $time = '2026-11-30 19:14:50', string $details = '', string $environment = 'production'): string
    {
        return '['.$time.'] '.$environment.'.'.strtoupper($level).': '.$message.($details === '' ? '' : "\n".$details)."\n";
    }

    /**
     * Get the text of a log file that is larger than the part of a file that is read, which starts with one entry and
     * ends with another, with enough in between that the first one is out of reach.
     */
    public static function beyondTheWindow(string $firstMessage, string $lastMessage): string
    {
        $filler = self::entry('debug', str_repeat('x', 200));

        return self::entry('info', $firstMessage)
            .str_repeat($filler, intdiv(LogReader::WINDOW_BYTES, strlen($filler)) + 1)
            .self::entry('info', $lastMessage);
    }
}
