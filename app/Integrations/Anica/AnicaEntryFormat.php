<?php

namespace App\Integrations\Anica;

use App\Concerns\NormalizesEntryValues;
use App\Integrations\Contracts\EntryFormat;
use App\Integrations\Enums\ListField;
use Carbon\CarbonInterface;
use InvalidArgumentException;

/**
 * The shape of an Anica list entry: one flat record in Anica's vocabulary.
 *
 * The account's own data takes part in change detection: the status, score, how many episodes were watched, the dates,
 * which episodes were watched, the note and the reminder. The titles, the details of the anime itself and the note's
 * edit time are kept for display only.
 *
 * Normalization:
 * - Dates are calendar dates (Y-m-d) and carry no time of day.
 * - A score is a decimal with two places, the precision the list stores, so 8, 8.0 and "8.00" are one value.
 * - An empty text, such as a status or a note, is no text at all, and a note with neither a body nor an edit time is
 *   no note.
 * - The watched episode numbers are a set: they are sorted, because the order a provider returns them in means nothing.
 */
final class AnicaEntryFormat implements EntryFormat
{
    use NormalizesEntryValues;

    /**
     * Normalize an Anica record.
     *
     * @throws InvalidArgumentException When a score is not a finite number or a date is not a calendar date.
     */
    public function normalize(array $fields): array
    {
        return [
            'title_english' => $this->text($fields['title_english'] ?? null),
            'title_japanese' => $this->text($fields['title_japanese'] ?? null),
            'type' => $this->text($fields['type'] ?? null),
            'airing_status' => $this->text($fields['airing_status'] ?? null),
            'is_nsfw' => $this->nullableBool($fields['is_nsfw'] ?? null),
            'anilist_id' => $this->text($fields['anilist_id'] ?? null),
            'myanimelist_id' => $this->text($fields['myanimelist_id'] ?? null),
            'episodes_total' => $this->nullableInt($fields['episodes_total'] ?? null),
            'reported_episode_count' => $this->nullableInt($fields['reported_episode_count'] ?? null),
            'status' => $this->text($fields['status'] ?? null),
            'score' => $this->score($fields['score'] ?? null),
            'episodes_watched' => (int) ($fields['episodes_watched'] ?? 0),
            'started_at' => $this->date($fields['started_at'] ?? null),
            'completed_at' => $this->date($fields['completed_at'] ?? null),
            'watched_episode_numbers' => $this->episodeNumbers($fields['watched_episode_numbers'] ?? []),
            'note' => $this->note($fields['note'] ?? null),
            'reminder' => $this->reminder($fields['reminder'] ?? null),
        ];
    }

    public function comparedFields(array $fields): array
    {
        return [
            'status' => $fields['status'],
            'score' => $fields['score'],
            'episodes_watched' => $fields['episodes_watched'],
            'started_at' => $fields['started_at'],
            'completed_at' => $fields['completed_at'],
            'notes' => $fields['note']['body'] ?? null,
            'reminder' => $fields['reminder'],
            'watched_episode_numbers' => $fields['watched_episode_numbers'],
        ];
    }

    public function path(ListField $field): ?string
    {
        return match ($field) {
            ListField::Status => 'status',
            ListField::Score => 'score',
            ListField::EpisodesWatched => 'episodes_watched',
            ListField::EpisodesTotal => 'episodes_total',
            ListField::ChaptersRead, ListField::ChaptersTotal, ListField::VolumesRead, ListField::VolumesTotal => null,
            ListField::StartedAt => 'started_at',
            ListField::CompletedAt => 'completed_at',
            ListField::Notes => 'note.body',
        };
    }

    public function personalDetails(): array
    {
        return [
            'watched_episode_numbers' => __('Watched episode numbers'),
            'reminder' => __('Reminder'),
        ];
    }

    public function mediaDetails(): array
    {
        return [
            'title_english' => __('English title'),
            'title_japanese' => __('Japanese title'),
            'type' => __('Type'),
            'airing_status' => __('Airing status'),
            'is_nsfw' => __('Adult content'),
            'anilist_id' => __('AniList ID'),
            'myanimelist_id' => __('MyAnimeList ID'),
            'reported_episode_count' => __('Episodes reported by the provider'),
            'note.updated_at' => __('Note edited'),
        ];
    }

    /**
     * @throws InvalidArgumentException
     */
    private function score(mixed $score): ?string
    {
        if ($score === null) {
            return null;
        }

        if (! is_numeric($score) || ! is_finite((float) $score)) {
            throw new InvalidArgumentException('A score must be a finite number.');
        }

        return number_format((float) $score, 2, '.', '');
    }

    /**
     * Get a calendar date as Y-m-d, from a date with or without a time of day.
     *
     * @throws InvalidArgumentException
     */
    private function date(mixed $date): ?string
    {
        if ($date === null) {
            return null;
        }

        if ($date instanceof CarbonInterface) {
            return $date->format('Y-m-d');
        }

        if (is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1) {
            return $date;
        }

        throw new InvalidArgumentException('A date must be a calendar date.');
    }

    /**
     * @return list<int>
     */
    private function episodeNumbers(mixed $numbers): array
    {
        $numbers = array_map(intval(...), array_values((array) $numbers));

        sort($numbers, SORT_NUMERIC);

        return $numbers;
    }

    /**
     * @return array{body: string|null, updated_at: string|null}|null
     */
    private function note(mixed $note): ?array
    {
        if (! is_array($note)) {
            return null;
        }

        $body = $this->text($note['body'] ?? null);
        $updatedAt = $this->text($note['updated_at'] ?? null);

        return $body === null && $updatedAt === null ? null : ['body' => $body, 'updated_at' => $updatedAt];
    }

    /**
     * @return array{remind_at: string|null, when_finished: bool}|null
     */
    private function reminder(mixed $reminder): ?array
    {
        return is_array($reminder)
            ? ['remind_at' => $this->text($reminder['remind_at'] ?? null), 'when_finished' => (bool) ($reminder['when_finished'] ?? false)]
            : null;
    }
}
