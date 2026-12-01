<?php

namespace App\Backup;

use App\Enums\BackupTrigger;
use App\Enums\MediaType;
use App\Integrations\ProviderRegistry;
use App\Models\Connection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Chooses which of its lists, such as its anime and its manga, a connection backs up.
 *
 * What can be chosen is what the connection's provider supplies, and at least one list is always backed up. Switching a
 * list off only stops its backups: what it stored, its versions and its snapshot files, stays, and the snapshots page
 * still shows it. Switching a list on queues its first backup right away, so that it does not wait for the next
 * scheduled one, unless it was backed up so recently that a backup by hand would be refused (see ManualBackupLimit).
 *
 * This is the one place that decides it, so every provider that supplies more than one kind of list is chosen from in
 * the same way.
 */
final class ListSelection
{
    public function __construct(
        private readonly ProviderRegistry $providers,
        private readonly BackupQueue $queue,
    ) {}

    /**
     * Get the kinds of list the connection's provider supplies, which is anime alone for a provider that is no longer
     * registered.
     *
     * @return list<MediaType>
     */
    public function available(Connection $connection): array
    {
        return $this->providers->has($connection->provider)
            ? $this->providers->mediaTypes($connection->provider)
            : [MediaType::Anime];
    }

    /**
     * Back up exactly the given kinds of list, and return the ones that were switched on.
     *
     * @param  list<MediaType>  $types
     * @return list<MediaType> The kinds of list that were not backed up before.
     *
     * @throws InvalidArgumentException When no kind is given, or one is that the provider does not supply.
     */
    public function apply(Connection $connection, array $types): array
    {
        $available = $this->available($connection);

        $unsupported = array_filter($types, fn (MediaType $type): bool => ! in_array($type, $available, true));

        if ($types === [] || $unsupported !== []) {
            throw new InvalidArgumentException('Choose at least one list that the provider supplies.');
        }

        $switchedOn = DB::transaction(function () use ($connection, $available, $types): array {
            $switchedOn = [];

            foreach ($available as $type) {
                $enable = in_array($type, $types, true);
                $list = $connection->lists()->where('media_type', $type)->first();

                if ($list === null) {
                    $connection->lists()->create(['media_type' => $type, 'enabled' => $enable]);
                } elseif ($list->enabled !== $enable) {
                    $list->update(['enabled' => $enable]);
                } else {
                    continue;
                }

                if ($enable) {
                    $switchedOn[] = $type;
                }
            }

            return $switchedOn;
        });

        $connection->unsetRelation('lists');

        if ($connection->isConnected()) {
            foreach ($switchedOn as $type) {
                $this->queue->dispatchList($connection, BackupTrigger::Manual, $type, limited: true);
            }
        }

        return $switchedOn;
    }
}
