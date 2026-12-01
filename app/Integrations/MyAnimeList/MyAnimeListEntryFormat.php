<?php

namespace App\Integrations\MyAnimeList;

use App\Integrations\Contracts\EntryFormat;
use App\Integrations\Enums\ListField;
use InvalidArgumentException;

/**
 * The shape of a MyAnimeList anime list entry: one flat record that keeps the names and values of MyAnimeList's API.
 * The manga list has its own format (see MyAnimeListMangaEntryFormat).
 *
 * The record is an element of the list endpoint's `data` array with its `node` (the anime) and its `list_status` (the
 * account's own data) laid side by side. Each field keeps the name it has in the API, and nothing is renamed to match
 * another provider. The anime's own `status`, whether it is still airing, is left out: it says nothing about the
 * account's list and it changes as the anime airs, so a backup would only record it going stale.
 *
 * The account's own data takes part in change detection: the status, score, watched episode count, rewatch details,
 * priority, tags, comments and dates. The details of the anime, and the time MyAnimeList last updated the entry, are
 * kept for display only.
 *
 * Normalization:
 * - MyAnimeList scores from 1 to 10 and uses 0 for no score, which is no score here. It counts an unknown number of
 *   episodes as 0, which is an unknown total here.
 * - A date is kept exactly as MyAnimeList writes it. It may stop at the month or the year ("2017-05", "2017"), and a
 *   backup never invents the rest.
 * - The tags are a set: they are sorted, because the order MyAnimeList returns them in means nothing.
 * - An empty text, such as a status or a comment, is no text at all.
 */
final class MyAnimeListEntryFormat implements EntryFormat
{
    use NormalizesMyAnimeListValues;

    /**
     * Normalize a MyAnimeList record.
     *
     * @throws InvalidArgumentException When a date is not a date MyAnimeList writes.
     */
    public function normalize(array $fields): array
    {
        return [
            'alternative_titles' => $this->alternativeTitles($fields['alternative_titles'] ?? null),
            'media_type' => $this->text($fields['media_type'] ?? null),
            'num_episodes' => $this->knownCount($fields['num_episodes'] ?? null),
            'nsfw' => $this->text($fields['nsfw'] ?? null),
            'status' => $this->text($fields['status'] ?? null),
            'score' => $this->knownCount($fields['score'] ?? null),
            'num_episodes_watched' => (int) ($fields['num_episodes_watched'] ?? 0),
            'is_rewatching' => $this->nullableBool($fields['is_rewatching'] ?? null),
            'num_times_rewatched' => $this->nullableInt($fields['num_times_rewatched'] ?? null),
            'priority' => $this->nullableInt($fields['priority'] ?? null),
            'rewatch_value' => $this->nullableInt($fields['rewatch_value'] ?? null),
            'tags' => $this->tags($fields['tags'] ?? []),
            'comments' => $this->text($fields['comments'] ?? null),
            'start_date' => $this->date($fields['start_date'] ?? null),
            'finish_date' => $this->date($fields['finish_date'] ?? null),
            'updated_at' => $this->text($fields['updated_at'] ?? null),
        ];
    }

    public function comparedFields(array $fields): array
    {
        return [
            'status' => $fields['status'],
            'score' => $fields['score'],
            'num_episodes_watched' => $fields['num_episodes_watched'],
            'is_rewatching' => $fields['is_rewatching'],
            'num_times_rewatched' => $fields['num_times_rewatched'],
            'priority' => $fields['priority'],
            'rewatch_value' => $fields['rewatch_value'],
            'tags' => $fields['tags'],
            'comments' => $fields['comments'],
            'start_date' => $fields['start_date'],
            'finish_date' => $fields['finish_date'],
        ];
    }

    public function path(ListField $field): ?string
    {
        return match ($field) {
            ListField::Status => 'status',
            ListField::Score => 'score',
            ListField::EpisodesWatched => 'num_episodes_watched',
            ListField::EpisodesTotal => 'num_episodes',
            ListField::ChaptersRead, ListField::ChaptersTotal, ListField::VolumesRead, ListField::VolumesTotal => null,
            ListField::StartedAt => 'start_date',
            ListField::CompletedAt => 'finish_date',
            ListField::Notes => 'comments',
        };
    }

    public function personalDetails(): array
    {
        return [
            'is_rewatching' => __('Rewatching'),
            'num_times_rewatched' => __('Times rewatched'),
            'rewatch_value' => __('Rewatch value'),
            'priority' => __('Priority'),
            'tags' => __('Tags'),
        ];
    }

    public function mediaDetails(): array
    {
        return [
            'alternative_titles.en' => __('English title'),
            'alternative_titles.ja' => __('Japanese title'),
            'alternative_titles.synonyms' => __('Synonyms'),
            'media_type' => __('Type'),
            'nsfw' => __('Adult content rating'),
            'updated_at' => __('Updated on MyAnimeList'),
        ];
    }
}
