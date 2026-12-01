<?php

namespace App\Backup;

use App\Enums\BackupDecision;
use App\Enums\MediaType;
use App\Integrations\Data\MediaList;
use App\Integrations\ProviderRegistry;
use App\Models\Connection;
use App\Models\ListVersion;

/**
 * Decides what a backup does with a verified, complete list.
 *
 * The list is compared with the current version of the connection's list of the same kind and nothing else, so what
 * it was earlier does not matter, and the other kinds of list never take part: a list that returns to older content after a different version in between is a change like any other.
 * The first list a connection ever has becomes version 1, whatever it holds, because an account with an empty list
 * has a real list that is empty. A list with the same personal content as the current version is unchanged: it
 * stores nothing, so neither working version rotates and no file is written.
 *
 * The planner only reads. It stores nothing and never talks to a provider.
 */
final class BackupPlanner
{
    public function __construct(
        private readonly ListCanonicalizer $canonicalizer,
        private readonly ListVersionReader $reader,
        private readonly ListComparator $comparator,
        private readonly ProviderRegistry $registry,
    ) {}

    /**
     * Plan the backup of a verified list of a kind of media for a connection.
     *
     * A new version is numbered one higher than the current version, and its added, removed and updated counts are
     * taken against the current version's entries. A list with no version has nothing to compare with, so the first
     * version counts all of its entries as added.
     */
    public function plan(Connection $connection, MediaList $list, MediaType $type = MediaType::Anime): BackupPlan
    {
        $candidate = $this->canonicalizer->canonicalize($this->registry->entryFormat($connection->provider, $type), $list);
        $current = $connection->lists()->where('media_type', $type)->first()?->currentVersion;

        if ($current === null) {
            $changes = $this->comparator->compare($this->canonicalizer->fromEntries([]), $candidate);

            return new BackupPlan(BackupDecision::Initial, $candidate, 1, $changes, $type);
        }

        if ($this->isIdenticalByHash($current, $candidate)) {
            return new BackupPlan(BackupDecision::Unchanged, $candidate, null, new ListChanges, $type);
        }

        $changes = $this->comparator->compare($this->reader->read($current), $candidate);

        if ($changes->isEmpty()) {
            return new BackupPlan(BackupDecision::Unchanged, $candidate, null, $changes, $type);
        }

        return new BackupPlan(BackupDecision::Changed, $candidate, $current->version_number + 1, $changes, $type);
    }

    /**
     * Determine whether the current version's stored hash already shows it holds the candidate's content.
     *
     * Only a version stored under the current format can say so without reading its entries. For any other the
     * entries are read again and hashed under the current format, so hashes of different formats never meet.
     */
    private function isIdenticalByHash(ListVersion $current, CanonicalList $candidate): bool
    {
        return $this->reader->isCurrentFormat($current)
            && hash_equals($current->content_hash, $candidate->contentHash);
    }
}
