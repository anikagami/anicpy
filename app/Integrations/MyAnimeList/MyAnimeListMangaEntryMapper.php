<?php

namespace App\Integrations\MyAnimeList;

use App\Integrations\Data\MediaEntry;
use App\Integrations\Exceptions\ProviderException;

/**
 * Maps one element of the `data` array of MyAnimeList's manga list endpoint to an entry in MyAnimeList's own record
 * (see MyAnimeListMangaEntryFormat). The anime list has its own mapper (see MyAnimeListEntryMapper).
 *
 * An element holds the manga as `node` and the account's own data as `list_status`. The entry keeps both as one flat
 * record with the names and values the API gives them. The account's status, score, read volume and chapter counts,
 * reread details, priority, tags, comments and dates take part in change detection; the manga's own details and the
 * time of the last update are kept for display only. The manga's own `status`, whether it is still being published,
 * is not kept, for the same reason an anime's airing status is not: it says nothing about the account's list and it
 * changes as the manga is published.
 *
 * An entry that does not have the expected shape is rejected as a whole. A response is never repaired or partly
 * accepted, because a silently altered entry would be recorded as a real change.
 */
final class MyAnimeListMangaEntryMapper
{
    use ReadsMyAnimeListValues;

    /**
     * Map one list entry.
     *
     * MyAnimeList's own values are kept as they are, including a score of 0 for no score and a count of 0 for an
     * unknown number of volumes or chapters, which the entry format reads as no score and an unknown total. A date
     * may stop at the month or the year ("2017-05", "2017") and stays that way. A field MyAnimeList leaves out of
     * `list_status`, such as the dates of an entry that has none, is a field the account has not set.
     *
     * @throws ProviderException When the entry is missing required data or holds a value of the wrong type.
     */
    public function map(mixed $item): MediaEntry
    {
        $node = is_array($item) ? ($item['node'] ?? null) : null;
        $status = is_array($item) ? ($item['list_status'] ?? null) : null;

        if (! is_array($node) || ! is_array($status)) {
            throw $this->invalid('entry');
        }

        $mangaId = $this->mediaId($node['id'] ?? null);
        $title = $this->nullableString($node['title'] ?? null, 'title');
        $score = $this->count($status['score'] ?? null, 'list_status.score');

        if ($score > 10) {
            throw $this->invalid('list_status.score');
        }

        return new MediaEntry(
            providerMediaId: $mangaId,
            title: $title === null || trim($title) === '' ? $mangaId : trim($title),
            fields: [
                'alternative_titles' => $this->alternativeTitles($node['alternative_titles'] ?? null),
                'media_type' => $this->nullableString($node['media_type'] ?? null, 'media_type'),
                'num_volumes' => $this->nullableCount($node['num_volumes'] ?? null, 'num_volumes'),
                'num_chapters' => $this->nullableCount($node['num_chapters'] ?? null, 'num_chapters'),
                'nsfw' => $this->nullableString($node['nsfw'] ?? null, 'nsfw'),
                'status' => $this->nullableString($status['status'] ?? null, 'list_status.status'),
                'score' => $score,
                'num_volumes_read' => $this->count($status['num_volumes_read'] ?? null, 'list_status.num_volumes_read'),
                'num_chapters_read' => $this->count($status['num_chapters_read'] ?? null, 'list_status.num_chapters_read'),
                'is_rereading' => $this->nullableBool($status['is_rereading'] ?? null, 'list_status.is_rereading'),
                'num_times_reread' => $this->nullableCount($status['num_times_reread'] ?? null, 'list_status.num_times_reread'),
                'priority' => $this->nullableCount($status['priority'] ?? null, 'list_status.priority'),
                'reread_value' => $this->nullableCount($status['reread_value'] ?? null, 'list_status.reread_value'),
                'tags' => $this->strings($status['tags'] ?? [], 'list_status.tags'),
                'comments' => $this->nullableString($status['comments'] ?? null, 'list_status.comments'),
                'start_date' => $this->date($status['start_date'] ?? null, 'list_status.start_date'),
                'finish_date' => $this->date($status['finish_date'] ?? null, 'list_status.finish_date'),
                'updated_at' => $this->nullableString($status['updated_at'] ?? null, 'list_status.updated_at'),
            ],
        );
    }
}
