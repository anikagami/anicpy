<?php

namespace Tests\Support;

use App\Backup\ArchiveBuilder;
use App\Backup\ArchiveFile;
use App\Backup\ArchiveWriter;
use App\Backup\BackupPlan;
use App\Backup\BackupPlanner;
use App\Backup\ListCanonicalizer;
use App\Backup\ListChanges;
use App\Backup\RunRecorder;
use App\Backup\VersionPromoter;
use App\Enums\BackupDecision;
use App\Enums\BackupTrigger;
use App\Enums\MediaType;
use App\Integrations\Anica\AnicaEntryFormat;
use App\Integrations\Data\MediaList;
use App\Integrations\ProviderRegistry;
use App\Models\BackupRun;
use App\Models\Connection;
use App\Models\Snapshot;
use Carbon\CarbonImmutable;

/**
 * Builds archive files for tests.
 */
class Archives
{
    /**
     * Build the archive file of a connection's next backup.
     *
     * @param  MediaList|null  $list  The list to back up, two entries by default.
     * @param  string  $createdAt  The UTC time the snapshot is made.
     */
    public static function fileFor(Connection $connection, ?MediaList $list = null, string $createdAt = '2026-11-27 03:00:00'): ArchiveFile
    {
        $plan = self::plan($connection, $list ?? CanonicalEntries::populatedList());

        return app(ArchiveBuilder::class)->build($connection, $plan, CarbonImmutable::parse($createdAt, 'UTC'));
    }

    /**
     * Plan the connection's next backup, with a provider that is not registered planned as a first version.
     *
     * A provider that is not registered has no entry format of its own, so its list is read as Anica's.
     */
    public static function plan(Connection $connection, MediaList $list): BackupPlan
    {
        if (app(ProviderRegistry::class)->has($connection->provider)) {
            return app(BackupPlanner::class)->plan($connection, $list);
        }

        return new BackupPlan(BackupDecision::Initial, app(ListCanonicalizer::class)->canonicalize(new AnicaEntryFormat, $list), 1, new ListChanges);
    }

    /**
     * Plan the connection's next backup, write its archive file and start its run, ready to be promoted.
     *
     * The backups disk must be faked by the test.
     *
     * @param  string  $createdAt  The UTC time the snapshot is made.
     * @return array{plan: BackupPlan, file: ArchiveFile, run: BackupRun}
     */
    public static function prepare(Connection $connection, MediaList $list, string $createdAt = '2026-11-27 03:00:00', MediaType $type = MediaType::Anime): array
    {
        $plan = app(BackupPlanner::class)->plan($connection, $list, $type);
        $file = app(ArchiveBuilder::class)->build($connection, $plan, CarbonImmutable::parse($createdAt, 'UTC'));
        app(ArchiveWriter::class)->write($file);

        return ['plan' => $plan, 'file' => $file, 'run' => app(RunRecorder::class)->start($connection, BackupTrigger::Manual, $type)];
    }

    /**
     * Store the list as the connection's next version, as a finished backup does: the archive file is written and
     * indexed, the version and its entries are inserted and the connection's pointers move.
     *
     * The backups disk must be faked by the test.
     *
     * @param  string  $createdAt  The UTC time the snapshot is made.
     */
    public static function store(Connection $connection, MediaList $list, string $createdAt = '2026-11-27 03:00:00', MediaType $type = MediaType::Anime): Snapshot
    {
        ['plan' => $plan, 'file' => $file, 'run' => $run] = self::prepare($connection, $list, $createdAt, $type);

        return app(VersionPromoter::class)->promote($connection, $run, $plan, $file, CarbonImmutable::parse($createdAt, 'UTC'));
    }
}
