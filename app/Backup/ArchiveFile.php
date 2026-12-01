<?php

namespace App\Backup;

/**
 * A snapshot ready to be written: the gzip-compressed JSON document, where it belongs and how to verify it.
 */
final readonly class ArchiveFile
{
    /**
     * @param  string  $path  The path relative to the backups disk.
     * @param  string  $temporaryPath  Where the bytes are written first, in the same directory tree as the final path so
     *                                 that moving them into place is an atomic rename. Unique to this build.
     * @param  string  $contents  The gzip-compressed JSON document.
     * @param  string  $checksum  The SHA-256 of the compressed bytes, as 64 lowercase hexadecimal characters.
     * @param  int  $sizeBytes  The number of compressed bytes.
     */
    public function __construct(
        public string $path,
        public string $temporaryPath,
        public string $contents,
        public string $checksum,
        public int $sizeBytes,
    ) {}
}
