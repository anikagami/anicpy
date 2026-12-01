<?php

namespace App\Backup;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Writes archive files to the private backups disk so that a reader never sees half of one.
 *
 * The bytes go to a temporary file in the connection's own directory, on the same filesystem as the destination.
 * They are read back and checked against the SHA-256 and size that were expected, and only a file that matches is
 * renamed to its final path, which is atomic on a local disk. A file at the final path is therefore always complete
 * and always the bytes that were meant to be there. A failure at any point removes the temporary file and leaves
 * the final path untouched.
 *
 * An archive that already exists is never overwritten, whatever its content: it may be the only copy of a version.
 * The check is made before writing and again just before the rename. Writers for one connection are serialized
 * by the backup service, which is what makes the second check sufficient.
 */
final class ArchiveWriter
{
    /**
     * The disk that holds every archive: private, local and never served.
     */
    public const DISK = 'backups';

    /**
     * Write the archive file to its final path.
     *
     * @throws ArchiveException When the file cannot be written or verified, or a file already exists at its path.
     */
    public function write(ArchiveFile $file): void
    {
        $disk = Storage::disk(self::DISK);

        $this->assertFree($disk, $file);

        try {
            $this->store($disk, $file);
        } catch (Throwable $exception) {
            $this->discard($disk, $file->temporaryPath);

            throw $exception instanceof ArchiveException
                ? $exception
                : new ArchiveException('The snapshot could not be written.', previous: $exception);
        }
    }

    /**
     * @throws ArchiveException
     */
    private function store(Filesystem $disk, ArchiveFile $file): void
    {
        if ($disk->put($file->temporaryPath, $file->contents) === false) {
            throw new ArchiveException('The snapshot could not be written.');
        }

        $this->verify($disk, $file);
        $this->assertFree($disk, $file);

        $this->moveIntoPlace($disk, $file);
    }

    /**
     * @throws ArchiveException
     */
    private function moveIntoPlace(Filesystem $disk, ArchiveFile $file): void
    {
        try {
            $moved = $disk->move($file->temporaryPath, $file->path);
        } catch (Throwable $exception) {
            throw new ArchiveException('The snapshot could not be moved into place.', previous: $exception);
        }

        if (! $moved) {
            throw new ArchiveException('The snapshot could not be moved into place.');
        }
    }

    /**
     * Check the bytes that were stored, not the bytes that were meant to be stored.
     *
     * @throws ArchiveException
     */
    private function verify(Filesystem $disk, ArchiveFile $file): void
    {
        $stored = $disk->get($file->temporaryPath);

        if ($stored === null || strlen($stored) !== $file->sizeBytes || ! hash_equals($file->checksum, hash('sha256', $stored))) {
            throw new ArchiveException('The stored snapshot does not match what was written, so it was discarded.');
        }
    }

    /**
     * @throws ArchiveException
     */
    private function assertFree(Filesystem $disk, ArchiveFile $file): void
    {
        if ($disk->exists($file->path)) {
            throw new ArchiveException('An archive file already exists at this path and is never overwritten.');
        }
    }

    private function discard(Filesystem $disk, string $path): void
    {
        try {
            $disk->delete($path);
        } catch (Throwable) {
            // A leftover temporary file is harmless and is removed by recovery.
        }
    }
}
