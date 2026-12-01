<?php

namespace App\Logs;

use App\Enums\LogLevel;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\FilesystemException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Reads, downloads and deletes the application's log files, which sit together in the logs folder.
 *
 * Only a file that this class lists can be read, downloaded or deleted, so a name that came from a request can never
 * reach another file. A log can grow without bound, so only the last WINDOW_BYTES of a file are read, which keeps the time
 * and the memory a read takes the same however large the file is. The excerpt says when the start of a file was left
 * out. Text that is not valid UTF-8 is replaced, so that what is shown can always be sent to the browser.
 */
final class LogReader
{
    /**
     * The disk that holds the log files.
     */
    public const DISK = 'logs';

    /**
     * How much of the end of a file is read.
     */
    public const WINDOW_BYTES = 5 * 1024 * 1024;

    /**
     * How long the summary of an entry can be, in characters, before it is shortened.
     */
    public const SUMMARY_CHARACTERS = 240;

    /**
     * How long the details of an entry can be, in characters, before they are cut off.
     */
    public const DETAILS_CHARACTERS = 20000;

    private const LEVELS = 'EMERGENCY|ALERT|CRITICAL|ERROR|WARNING|NOTICE|INFO|DEBUG';

    /**
     * What an entry starts with: [2026-11-30 19:14:50] production.ERROR:
     */
    private const HEADER = '\[(?<time>\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}[^\]]*)\] (?<environment>[\w\-]+)\.(?<level>'.self::LEVELS.'): ';

    private const ENTRY_START = '/^(?='.self::HEADER.')/m';

    private const ENTRY = '/\A'.self::HEADER.'(?<body>.*)\z/s';

    /**
     * Get the log files, the most recently written first.
     *
     * @return Collection<int, LogFile>
     */
    public function files(): Collection
    {
        return collect(Storage::disk(self::DISK)->files())
            ->filter(fn (string $path): bool => str_ends_with($path, '.log'))
            ->map(fn (string $path): ?LogFile => $this->describe($path))
            ->filter()
            ->sort(fn (LogFile $a, LogFile $b): int => [$b->modifiedAt->getTimestamp(), $b->name] <=> [$a->modifiedAt->getTimestamp(), $a->name])
            ->values();
    }

    /**
     * Get the log file with this name, or null when there is none.
     */
    public function find(string $name): ?LogFile
    {
        return $this->files()->first(fn (LogFile $file): bool => $file->name === $name);
    }

    /**
     * Get the newest entries of the file that have the level and contain the text, newest first.
     *
     * @param  LogLevel|null  $level  Only entries of this level, or every level when null.
     * @param  string  $search  Only entries that contain this text, whatever its case, or every entry when empty.
     * @param  int  $limit  How many entries to list at most.
     */
    public function excerpt(LogFile $file, ?LogLevel $level, string $search, int $limit): LogExcerpt
    {
        [$contents, $partial] = $this->tail($file);

        $search = trim($search);
        $entries = [];
        $hasMore = false;

        foreach (array_reverse(preg_split(self::ENTRY_START, $contents) ?: []) as $chunk) {
            $entry = $this->parse($chunk);

            if ($entry === null || ! $this->matches($entry, $level, $search)) {
                continue;
            }

            if (count($entries) === $limit) {
                $hasMore = true;

                break;
            }

            $entries[] = $entry;
        }

        return new LogExcerpt($entries, $hasMore, $partial);
    }

    /**
     * Download the file as plain text. The file is streamed, so a large one is not held in memory.
     */
    public function download(LogFile $file): StreamedResponse
    {
        return Storage::disk(self::DISK)->download($file->name, $file->name, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Get whether the application is writing to the file now, which means that it can be emptied but not removed.
     *
     * A process that runs for a long time, such as the queue worker, keeps its log file open. If the file were
     * removed, the process would go on writing to a file that no one can reach, and what it logs would be lost until
     * it restarts. The files that are in use come from the logging configuration: the file of a single channel, and
     * the file of a daily channel that carries today's date.
     */
    public function isBeingWritten(LogFile $file): bool
    {
        return in_array($file->name, $this->namesInUse(), true);
    }

    /**
     * Delete the file, or empty it when the application is writing to it.
     *
     * @return bool Whether the file was emptied, which means that it is still there.
     *
     * @throws LogException When the file could not be deleted or emptied.
     */
    public function delete(LogFile $file): bool
    {
        $disk = Storage::disk(self::DISK);
        $emptied = $this->isBeingWritten($file);

        if (! ($emptied ? $disk->put($file->name, '') : $disk->delete($file->name))) {
            throw new LogException('The log file could not be deleted.');
        }

        return $emptied;
    }

    /**
     * @return list<string>
     */
    private function namesInUse(): array
    {
        $names = [];

        foreach ($this->channelsInUse((string) config('logging.default')) as $channel) {
            $path = config("logging.channels.{$channel}.path");

            if (! is_string($path)) {
                continue;
            }

            $driver = config("logging.channels.{$channel}.driver");
            $info = pathinfo($path);
            $extension = isset($info['extension']) ? ".{$info['extension']}" : '';

            if ($driver === 'single') {
                $names[] = $info['basename'];
            } elseif ($driver === 'daily') {
                $names[] = "{$info['filename']}-".now()->format('Y-m-d').$extension;
            }
        }

        return $names;
    }

    /**
     * Get the log channels that the given channel writes to, following a stack to the channels in it.
     *
     * @return list<string>
     */
    private function channelsInUse(string $channel, int $depth = 0): array
    {
        if (config("logging.channels.{$channel}.driver") !== 'stack' || $depth >= 5) {
            return [$channel];
        }

        return array_merge(...array_map(
            fn (string $inner): array => $this->channelsInUse($inner, $depth + 1),
            (array) config("logging.channels.{$channel}.channels"),
        ));
    }

    private function describe(string $path): ?LogFile
    {
        $disk = Storage::disk(self::DISK);

        try {
            return new LogFile($path, $disk->size($path), CarbonImmutable::createFromTimestamp($disk->lastModified($path)));
        } catch (FilesystemException) {
            return null;
        }
    }

    /**
     * Read the end of the file.
     *
     * @return array{0: string, 1: bool} The text, and whether the start of the file was left out.
     */
    private function tail(LogFile $file): array
    {
        $stream = Storage::disk(self::DISK)->readStream($file->name);

        if (! is_resource($stream)) {
            return ['', false];
        }

        try {
            $offset = max(0, (int) (fstat($stream)['size'] ?? 0) - self::WINDOW_BYTES);

            if ($offset > 0) {
                fseek($stream, $offset);
            }

            $contents = (string) stream_get_contents($stream);
        } finally {
            fclose($stream);
        }

        return [mb_scrub($contents), $offset > 0];
    }

    /**
     * Split the text of one entry into its parts. Text that does not start like an entry, such as what is left of an
     * entry cut in half at the start of the window, gives null.
     */
    private function parse(string $chunk): ?LogEntry
    {
        if (preg_match(self::ENTRY, $chunk, $match) !== 1) {
            return null;
        }

        $body = rtrim($match['body']);
        [$firstLine, $rest] = [...(preg_split('/\R/', $body, 2) ?: [$body]), ''];

        $tooLong = mb_strlen($firstLine) > self::SUMMARY_CHARACTERS;
        $details = $tooLong ? $body : trim($rest);

        return new LogEntry(
            $match['time'],
            $match['environment'],
            LogLevel::from(strtolower($match['level'])),
            $tooLong ? Str::limit($firstLine, self::SUMMARY_CHARACTERS, '…') : $firstLine,
            $details === '' ? null : Str::limit($details, self::DETAILS_CHARACTERS, '…'),
        );
    }

    private function matches(LogEntry $entry, ?LogLevel $level, string $search): bool
    {
        if ($level !== null && $entry->level !== $level) {
            return false;
        }

        return $search === '' || Str::contains($entry->summary."\n".$entry->details, $search, ignoreCase: true);
    }
}
