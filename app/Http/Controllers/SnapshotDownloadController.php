<?php

namespace App\Http\Controllers;

use App\Backup\ArchiveException;
use App\Backup\SnapshotReader;
use App\Models\Snapshot;
use Closure;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * Serves snapshot files from the private backups disk to the signed-in administrator.
 *
 * The files are never reachable by URL: the disk is not served, and these routes sit behind authentication. Both
 * formats come from the same stored file, after it has been checked against its recorded checksum, so the
 * decompressed JSON is exactly the document inside the compressed one.
 */
class SnapshotDownloadController extends Controller
{
    public function __construct(private readonly SnapshotReader $reader) {}

    /**
     * Download the archive file as stored, gzip-compressed.
     */
    public function archive(Snapshot $snapshot): Response
    {
        return $this->download($snapshot, $this->reader->compressed(...), 'application/gzip', basename($snapshot->path));
    }

    /**
     * Download the same document decompressed, as plain JSON.
     */
    public function json(Snapshot $snapshot): Response
    {
        return $this->download($snapshot, $this->reader->json(...), 'application/json', Str::beforeLast(basename($snapshot->path), '.gz'));
    }

    /**
     * @param  Closure(Snapshot): string  $read
     */
    private function download(Snapshot $snapshot, Closure $read, string $contentType, string $fileName): Response
    {
        try {
            $contents = $read($snapshot);
        } catch (ArchiveException $exception) {
            abort($this->reader->exists($snapshot) ? 500 : 404, $exception->getMessage());
        }

        $connection = $snapshot->connection;
        $prefix = Str::slug("{$connection->provider} {$connection->username} {$snapshot->media_type->archiveDirectory()}");

        return response($contents, 200, [
            'Content-Type' => $contentType,
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, "{$prefix}-{$fileName}", 'snapshot.json'),
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
