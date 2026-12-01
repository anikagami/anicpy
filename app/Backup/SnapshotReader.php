<?php

namespace App\Backup;

use App\Enums\MediaType;
use App\Integrations\Data\MediaEntry;
use App\Integrations\ProviderRegistry;
use App\Models\Snapshot;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Reads a snapshot's archive file back from the private backups disk.
 *
 * Bytes are only ever handed out after they match the size and SHA-256 the snapshot index recorded when the file was
 * written, so a download or a comparison can never be made from a file that was truncated, edited or swapped.
 *
 * A snapshot can also be read back as a list. It is normalized and hashed again under the current format, exactly as
 * a stored version is (see ListVersionReader), by the entry format of the provider the snapshot belongs to, so the
 * lists of two archives, or of an archive and a stored version, are compared by the same logic whatever format
 * their own hashes were made under.
 */
final class SnapshotReader
{
    public function __construct(private readonly ListCanonicalizer $canonicalizer, private readonly ProviderRegistry $registry) {}

    /**
     * Determine whether the snapshot's archive file is on the disk.
     */
    public function exists(Snapshot $snapshot): bool
    {
        try {
            return Storage::disk(ArchiveWriter::DISK)->exists($snapshot->path);
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }

    /**
     * Get the archive file exactly as stored: the gzip-compressed JSON document.
     *
     * @throws ArchiveException When the file is missing, cannot be read or does not match its recorded checksum.
     */
    public function compressed(Snapshot $snapshot): string
    {
        if (! $this->exists($snapshot)) {
            throw new ArchiveException('The snapshot file is missing from the archive.');
        }

        try {
            $bytes = Storage::disk(ArchiveWriter::DISK)->get($snapshot->path);
        } catch (Throwable $exception) {
            throw new ArchiveException('The snapshot file could not be read.', previous: $exception);
        }

        if ($bytes === null || strlen($bytes) !== $snapshot->size_bytes || ! hash_equals($snapshot->file_checksum, hash('sha256', $bytes))) {
            throw new ArchiveException('The snapshot file does not match its recorded checksum, so it was not used.');
        }

        return $bytes;
    }

    /**
     * Get the snapshot's JSON document, decompressed.
     *
     * @throws ArchiveException When the file cannot be read, does not match its checksum or is not valid gzip.
     */
    public function json(Snapshot $snapshot): string
    {
        $json = @gzdecode($this->compressed($snapshot));

        if ($json === false) {
            throw new ArchiveException('The snapshot file could not be decompressed.');
        }

        return $json;
    }

    /**
     * Read the complete list that the snapshot holds, in canonical form under the current hash format.
     *
     * @throws ArchiveException When the file cannot be read, does not match its checksum or does not hold a list this
     *                          version of the application understands.
     */
    public function list(Snapshot $snapshot): CanonicalList
    {
        $json = $this->json($snapshot);

        try {
            $document = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

            if (! is_array($document) || ($document['schema_version'] ?? null) !== SnapshotSerializer::SCHEMA_VERSION || ! is_array($document[$snapshot->media_type->listKey()] ?? null)) {
                throw new ArchiveException('The snapshot file is not a snapshot this version of the application understands.');
            }

            $format = $this->registry->entryFormat($snapshot->connection->provider, $snapshot->media_type);

            return $this->canonicalizer->fromEntries(array_map(
                fn (mixed $item): CanonicalEntry => $this->canonicalizer->entry($format, $this->providerEntry($item, $snapshot->media_type)),
                $document[$snapshot->media_type->listKey()],
            ));
        } catch (ArchiveException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new ArchiveException('The snapshot file could not be read as a list.', previous: $exception);
        }
    }

    /**
     * @throws ArchiveException When the item is not an exported entry.
     */
    private function providerEntry(mixed $item, MediaType $type): MediaEntry
    {
        if (! is_array($item) || ! isset($item[$type->idKey()], $item['title'])) {
            throw new ArchiveException('The snapshot file holds an entry that cannot be read.');
        }

        return new MediaEntry(
            providerMediaId: (string) $item[$type->idKey()],
            title: (string) $item['title'],
            fields: Arr::except($item, [$type->idKey(), 'title']),
        );
    }
}
