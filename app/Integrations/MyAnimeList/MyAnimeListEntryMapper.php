<?php

namespace App\Integrations\MyAnimeList;

use App\Integrations\Data\MediaEntry;
use App\Integrations\Exceptions\ProviderException;

/**
 * Maps one element of the `data` array of MyAnimeList's anime list endpoint to an entry in MyAnimeList's own record
 * (see MyAnimeListEntryFormat). The manga list has its own mapper (see MyAnimeListMangaEntryMapper).
 *
 * An element holds the anime as `node` and the account's own data as `list_status`. The entry keeps both as one flat
 * record with the names and values the API gives them. The account's status, score, watched episode count, rewatch
 * details, priority, tags, comments and dates take part in change detection; the anime's own details and the time of
 * the last update are kept for display only. The anime's own `status`, whether it is still airing, is not kept. MyAnimeList
 * does not say which episodes were watched, only how many.
 *
 * An entry that does not have the expected shape is rejected as a whole. A response is never repaired or partly
 * accepted, because a silently altered entry would be recorded as a real change.
 */
final class MyAnimeListEntryMapper
{
    use ReadsMyAnimeListValues;

    /**
     * Map one list entry.
     *
     * MyAnimeList's own values are kept as they are, including a score of 0 for no score and a count of 0 for an
     * unknown number of episodes, which the entry format reads as no score and an unknown total. A date may stop at
     * the month or the year ("2017-05", "2017") and stays that way. A field MyAnimeList leaves out of `list_status`,
     * such as the dates of an entry that has none, is a field the account has not set.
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

        $animeId = $this->mediaId($node['id'] ?? null);
        $title = $this->nullableString($node['title'] ?? null, 'title');
        $score = $this->count($status['score'] ?? null, 'list_status.score');

        if ($score > 10) {
            throw $this->invalid('list_status.score');
        }

        return new MediaEntry(
            providerMediaId: $animeId,
            title: $title === null || trim($title) === '' ? $animeId : trim($title),
            fields: [
                'alternative_titles' => $this->alternativeTitles($node['alternative_titles'] ?? null),
                'media_type' => $this->nullableString($node['media_type'] ?? null, 'media_type'),
                'num_episodes' => $this->nullableCount($node['num_episodes'] ?? null, 'num_episodes'),
                'nsfw' => $this->nullableString($node['nsfw'] ?? null, 'nsfw'),
                'status' => $this->nullableString($status['status'] ?? null, 'list_status.status'),
                'score' => $score,
                'num_episodes_watched' => $this->count($status['num_episodes_watched'] ?? null, 'list_status.num_episodes_watched'),
                'is_rewatching' => $this->nullableBool($status['is_rewatching'] ?? null, 'list_status.is_rewatching'),
                'num_times_rewatched' => $this->nullableCount($status['num_times_rewatched'] ?? null, 'list_status.num_times_rewatched'),
                'priority' => $this->nullableCount($status['priority'] ?? null, 'list_status.priority'),
                'rewatch_value' => $this->nullableCount($status['rewatch_value'] ?? null, 'list_status.rewatch_value'),
                'tags' => $this->strings($status['tags'] ?? [], 'list_status.tags'),
                'comments' => $this->nullableString($status['comments'] ?? null, 'list_status.comments'),
                'start_date' => $this->date($status['start_date'] ?? null, 'list_status.start_date'),
                'finish_date' => $this->date($status['finish_date'] ?? null, 'list_status.finish_date'),
                'updated_at' => $this->nullableString($status['updated_at'] ?? null, 'list_status.updated_at'),
            ],
        );
    }
}
