<?php

namespace App\Integrations\MyAnimeList;

use App\Integrations\Contracts\EntryFormat;
use App\Integrations\Enums\ListField;
use InvalidArgumentException;

/**
 * The shape of a MyAnimeList manga list entry: one flat record that keeps the names and values of MyAnimeList's API.
 * The anime list has its own format (see MyAnimeListEntryFormat). The manga list also holds light novels, novels,
 * manhwa, manhua, one-shots and doujinshi, which MyAnimeList counts as manga.
 *
 * The record is an element of the manga list endpoint's `data` array with its `node` (the manga) and its `list_status`
 * (the account's own data) laid side by side. Each field keeps the name it has in the API, and nothing is renamed to
 * match another provider or the anime list. The manga's own `status`, whether it is still being published, is left
 * out: it says nothing about the account's list and it changes as the manga is published, so a backup would only
 * record it going stale.
 *
 * The account's own data takes part in change detection: the status, score, read volume and chapter counts, reread
 * details, priority, tags, comments and dates. The details of the manga, and the time MyAnimeList last updated the
 * entry, are kept for display only.
 *
 * Normalization is the anime list's (see NormalizesMyAnimeListValues), with a count of 0 volumes or chapters meaning
 * that MyAnimeList does not know the total, as is the case for a manga that is still being published.
 */
final class MyAnimeListMangaEntryFormat implements EntryFormat
{
    use NormalizesMyAnimeListValues;

    /**
     * Normalize a MyAnimeList manga record.
     *
     * @throws InvalidArgumentException When a date is not a date MyAnimeList writes.
     */
    public function normalize(array $fields): array
    {
        return [
            'alternative_titles' => $this->alternativeTitles($fields['alternative_titles'] ?? null),
            'media_type' => $this->text($fields['media_type'] ?? null),
            'num_volumes' => $this->knownCount($fields['num_volumes'] ?? null),
            'num_chapters' => $this->knownCount($fields['num_chapters'] ?? null),
            'nsfw' => $this->text($fields['nsfw'] ?? null),
            'status' => $this->text($fields['status'] ?? null),
            'score' => $this->knownCount($fields['score'] ?? null),
            'num_volumes_read' => (int) ($fields['num_volumes_read'] ?? 0),
            'num_chapters_read' => (int) ($fields['num_chapters_read'] ?? 0),
            'is_rereading' => $this->nullableBool($fields['is_rereading'] ?? null),
            'num_times_reread' => $this->nullableInt($fields['num_times_reread'] ?? null),
            'priority' => $this->nullableInt($fields['priority'] ?? null),
            'reread_value' => $this->nullableInt($fields['reread_value'] ?? null),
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
            'num_volumes_read' => $fields['num_volumes_read'],
            'num_chapters_read' => $fields['num_chapters_read'],
            'is_rereading' => $fields['is_rereading'],
            'num_times_reread' => $fields['num_times_reread'],
            'priority' => $fields['priority'],
            'reread_value' => $fields['reread_value'],
            'tags' => $fields['tags'],
            'comments' => $fields['comments'],
            'start_date' => $fields['start_date'],
            'finish_date' => $fields['finish_date'],
        ];
    }

    /**
     * A manga has chapters and volumes, not episodes, so the episode fields are ones it does not have.
     */
    public function path(ListField $field): ?string
    {
        return match ($field) {
            ListField::Status => 'status',
            ListField::Score => 'score',
            ListField::EpisodesWatched, ListField::EpisodesTotal => null,
            ListField::ChaptersRead => 'num_chapters_read',
            ListField::ChaptersTotal => 'num_chapters',
            ListField::VolumesRead => 'num_volumes_read',
            ListField::VolumesTotal => 'num_volumes',
            ListField::StartedAt => 'start_date',
            ListField::CompletedAt => 'finish_date',
            ListField::Notes => 'comments',
        };
    }

    /**
     * The chapters and volumes read are list fields, which the list shows as progress, so they are not repeated here.
     */
    public function personalDetails(): array
    {
        return [
            'is_rereading' => __('Rereading'),
            'num_times_reread' => __('Times reread'),
            'reread_value' => __('Reread value'),
            'priority' => __('Priority'),
            'tags' => __('Tags'),
        ];
    }

    /**
     * The chapter and volume totals are list fields too, and are shown with the progress.
     */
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
