<?php

namespace App\Backup;

use App\Models\Connection;
use Carbon\CarbonInterface;
use LogicException;

/**
 * Serializes a backup into the JSON document an archive file holds.
 *
 * The document is complete and self-contained: it names the provider, the account and the kind of list and carries
 * the whole list, so a snapshot can be read, compared and restored on its own, without the database that indexed it.
 * Entries are exported in canonical form, each one a flat record in its provider's own vocabulary. The list and the
 * ID of an entry are named as the kind of list names them (see MediaType), so an anime list is `animelist` of
 * entries with a `provider_anime_id` and a manga list is `mangalist` of entries with a `provider_manga_id`.
 *
 * The document is built field by field from the connection's identity and the candidate list. It never reads the
 * connection's credentials or any application setting, so no token, refresh token, client secret or key can end up
 * in an archive, and an archive can be downloaded and shared without exposing the account.
 */
final class SnapshotSerializer
{
    /**
     * The version of the document layout, so that a reader knows how to interpret an archive of any age.
     */
    public const SCHEMA_VERSION = 3;

    /**
     * Serialize the backup as readable JSON with sorted entries.
     *
     * @throws LogicException When the plan creates no version, because an unchanged list has no snapshot.
     */
    public function serialize(Connection $connection, BackupPlan $plan, CarbonInterface $createdAt): string
    {
        return json_encode(
            $this->document($connection, $plan, $createdAt),
            JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
    }

    /**
     * Build the document for the backup.
     *
     * @return array<string, mixed>
     *
     * @throws LogicException When the plan creates no version.
     */
    public function document(Connection $connection, BackupPlan $plan, CarbonInterface $createdAt): array
    {
        if ($plan->versionNumber === null) {
            throw new LogicException('An unchanged list creates no version, so there is no snapshot to serialize.');
        }

        return [
            'schema_version' => self::SCHEMA_VERSION,
            'provider' => $connection->provider,
            'media_type' => $plan->mediaType->value,
            'account_id' => $connection->provider_user_id,
            'username' => $connection->username,
            'backup_version' => $plan->versionNumber,
            'created_at' => $createdAt->toImmutable()->utc()->format('Y-m-d\TH:i:s\Z'),
            'content_hash' => $plan->candidate->contentHash,
            'hash_format_version' => $plan->candidate->hashFormatVersion,
            'entry_count' => count($plan->candidate),
            'change_summary' => $plan->changes->summary(),
            $plan->mediaType->listKey() => array_map(fn (CanonicalEntry $entry): array => $entry->toArray($plan->mediaType), $plan->candidate->entries),
        ];
    }
}
