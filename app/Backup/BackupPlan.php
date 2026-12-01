<?php

namespace App\Backup;

use App\Enums\BackupDecision;
use App\Enums\MediaType;

/**
 * What a backup will do with a verified list: store it as a new version, or leave the stored versions alone.
 */
final readonly class BackupPlan
{
    /**
     * @param  BackupDecision  $decision  Whether the list is the first version, the same as the current one, or a new one.
     * @param  CanonicalList  $candidate  The verified list in canonical form, hashed under the current format.
     * @param  int|null  $versionNumber  The number of the version this backup creates, null when it creates none.
     * @param  ListChanges  $changes  What the list adds, removes and modifies relative to the current version. The first
     *                                version has no current version, so all of its entries are added.
     * @param  MediaType  $mediaType  The kind of list this backup is of. Every later step reads it from the plan.
     */
    public function __construct(
        public BackupDecision $decision,
        public CanonicalList $candidate,
        public ?int $versionNumber,
        public ListChanges $changes,
        public MediaType $mediaType = MediaType::Anime,
    ) {}

    /**
     * Determine whether the backup stores a new version and snapshot.
     */
    public function createsVersion(): bool
    {
        return $this->decision !== BackupDecision::Unchanged;
    }
}
