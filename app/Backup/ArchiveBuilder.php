<?php

namespace App\Backup;

use App\Enums\MediaType;
use App\Models\Connection;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;
use LogicException;

/**
 * Compresses a backup's JSON document and decides where it is filed.
 *
 * Each connection has its own directory on the backups disk, `{provider}/{connection UUID}/`, so one account's
 * archive can never be mistaken for another's. Each kind of list has its own directory in it, so that the lists of an
 * account are separate files: the anime list's is the connection's directory itself, where its files have always
 * been, and the others' are named after the kind, such as `manga/` (see MediaType::archiveDirectory()). Finished
 * archives are filed beneath it by the UTC year and month they were made, `YYYY/MM/`, and named after that time and
 * the version, for example `20261127T030000Z-v0003.json.gz`, so names sort in the order they were made and a
 * version's file is recognizable at a glance. Files still being written live in the list's `tmp` directory, on the
 * same filesystem as their destination.
 *
 * The compressed bytes are the same for the same document, and their SHA-256 and size are what the snapshot index
 * and the write verification rely on.
 */
final class ArchiveBuilder
{
    /**
     * The directory, inside a connection's own, that holds files that are still being written.
     */
    public const TEMPORARY_DIRECTORY = 'tmp';

    public function __construct(private readonly SnapshotSerializer $serializer) {}

    /**
     * Build the archive file for a backup.
     *
     * @throws LogicException When the plan creates no version.
     * @throws ArchiveException When the document cannot be compressed or the connection's provider cannot name a directory.
     */
    public function build(Connection $connection, BackupPlan $plan, CarbonInterface $createdAt): ArchiveFile
    {
        $versionNumber = $plan->versionNumber
            ?? throw new LogicException('An unchanged list creates no version, so there is no archive file to build.');

        $contents = gzencode($this->serializer->serialize($connection, $plan, $createdAt), 9);

        if ($contents === false) {
            throw new ArchiveException('The snapshot could not be compressed.');
        }

        return new ArchiveFile(
            path: $this->path($connection, $versionNumber, $createdAt, $plan->mediaType),
            temporaryPath: $this->temporaryPath($connection, $plan->mediaType),
            contents: $contents,
            checksum: hash('sha256', $contents),
            sizeBytes: strlen($contents),
        );
    }

    /**
     * Get the directory that holds everything archived for a connection, every kind of list included, relative to the
     * backups disk.
     *
     * @throws ArchiveException When the provider identifier cannot be used as a directory name.
     */
    public function directory(Connection $connection): string
    {
        if (preg_match('/^[a-z0-9][a-z0-9_-]*$/', $connection->provider) !== 1) {
            throw new ArchiveException('The provider cannot be used to name an archive directory.');
        }

        return "{$connection->provider}/{$connection->uuid}";
    }

    /**
     * Get the directory that holds the archive files of one kind of list, relative to the backups disk.
     *
     * @throws ArchiveException When the provider identifier cannot be used as a directory name.
     */
    public function listDirectory(Connection $connection, MediaType $type = MediaType::Anime): string
    {
        $directory = $this->directory($connection);
        $subdirectory = $type->archiveDirectory();

        return $subdirectory === null ? $directory : "{$directory}/{$subdirectory}";
    }

    /**
     * Get the path of a version's archive file, relative to the backups disk.
     *
     * @throws ArchiveException When the provider identifier cannot be used as a directory name.
     */
    public function path(Connection $connection, int $versionNumber, CarbonInterface $createdAt, MediaType $type = MediaType::Anime): string
    {
        $createdAt = $createdAt->toImmutable()->utc();

        return sprintf(
            '%s/%s/%s-v%04d.json.gz',
            $this->listDirectory($connection, $type),
            $createdAt->format('Y/m'),
            $createdAt->format('Ymd\THis\Z'),
            $versionNumber,
        );
    }

    /**
     * Get a new, unique path for the file to be written to before it is moved into place.
     *
     * @throws ArchiveException When the provider identifier cannot be used as a directory name.
     */
    public function temporaryPath(Connection $connection, MediaType $type = MediaType::Anime): string
    {
        return sprintf('%s/%s/%s.part', $this->listDirectory($connection, $type), self::TEMPORARY_DIRECTORY, Str::uuid());
    }
}
