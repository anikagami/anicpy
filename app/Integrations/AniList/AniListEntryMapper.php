<?php

namespace App\Integrations\AniList;

use App\Enums\MediaType;
use App\Integrations\Data\MediaEntry;
use App\Integrations\Exceptions\ProviderException;
use Carbon\CarbonImmutable;

/**
 * Maps one element of the `entries` of AniList's list query to an entry in AniList's own record (see
 * AniListEntryFormat).
 *
 * An element is the account's own data with the anime or manga as `media`. The entry keeps both as one flat record
 * with the names the API gives them. An anime and a manga are the same record, read by the same rules, apart from
 * what counts progress: an anime has episodes, and a manga has chapters and volumes, which readers follow separately.
 * Three things are written differently than the API sends them, so that the record reads the same as the other
 * providers' and nothing is lost:
 *
 * - The titles, which AniList sends as `title`, are kept as `titles`. A record never holds a `title` of its own,
 *   because that is the name an export gives the title to display, and a record that had one would replace it.
 * - A date, which AniList sends as separate year, month and day, is one text that may stop at the month or the year
 *   ("2017-05", "2017"), and stays that way.
 * - A time, which AniList sends as a Unix timestamp, is an ISO 8601 time.
 *
 * The custom lists an anime is in are not kept, and a manga's are (see AniListProvider).
 *
 * An entry that does not have the expected shape is rejected as a whole. A response is never repaired or partly
 * accepted, because a silently altered entry would be recorded as a real change.
 */
final class AniListEntryMapper
{
    /**
     * Map one list entry of the given kind of list.
     *
     * A score of 0, which AniList uses for no score, is kept as it is, and the entry format reads it as no score. The
     * advanced scores are kept as the map of criteria to scores that AniList sends, and so are the custom lists of a
     * manga, as the map of each custom list's name to whether the entry is in it.
     *
     * @throws ProviderException When the entry is missing required data or holds a value of the wrong type.
     */
    public function map(mixed $item, MediaType $type = MediaType::Anime): MediaEntry
    {
        $media = is_array($item) ? ($item['media'] ?? null) : null;

        if (! is_array($item) || ! is_array($media)) {
            throw $this->invalid('entry');
        }

        $mediaId = $media['id'] ?? null;

        if (! is_int($mediaId) || $mediaId < 1) {
            throw $this->invalid('media.id');
        }

        $titles = $this->titles($media['title'] ?? null);

        return new MediaEntry(
            providerMediaId: (string) $mediaId,
            title: $titles['romaji'] ?? $titles['english'] ?? $titles['native'] ?? (string) $mediaId,
            fields: [
                'titles' => $titles,
                'synonyms' => $this->synonyms($media['synonyms'] ?? null),
                'format' => $this->nullableString($media['format'] ?? null, 'media.format'),
                ...$this->totals($media, $type),
                'idMal' => $this->nullableCount($media['idMal'] ?? null, 'media.idMal'),
                'isAdult' => $this->nullableBool($media['isAdult'] ?? null, 'media.isAdult'),
                'status' => $this->nullableString($item['status'] ?? null, 'status'),
                'score' => $this->number($item['score'] ?? null, 'score', 100),
                'progress' => $this->nullableCount($item['progress'] ?? null, 'progress'),
                ...$this->volumesRead($item, $type),
                'repeat' => $this->nullableCount($item['repeat'] ?? null, 'repeat'),
                'priority' => $this->nullableCount($item['priority'] ?? null, 'priority'),
                'private' => $this->nullableBool($item['private'] ?? null, 'private'),
                'hiddenFromStatusLists' => $this->nullableBool($item['hiddenFromStatusLists'] ?? null, 'hiddenFromStatusLists'),
                ...$this->customLists($item, $type),
                'advancedScores' => $this->advancedScores($item['advancedScores'] ?? null),
                'notes' => $this->nullableString($item['notes'] ?? null, 'notes'),
                'startedAt' => $this->date($item['startedAt'] ?? null, 'startedAt'),
                'completedAt' => $this->date($item['completedAt'] ?? null, 'completedAt'),
                'createdAt' => $this->time($item['createdAt'] ?? null, 'createdAt'),
                'updatedAt' => $this->time($item['updatedAt'] ?? null, 'updatedAt'),
            ],
        );
    }

    /**
     * Read how many there are to go through: an anime's episodes, or a manga's chapters and volumes.
     *
     * @param  array<mixed>  $media
     * @return array<string, int|null>
     *
     * @throws ProviderException
     */
    private function totals(array $media, MediaType $type): array
    {
        return match ($type) {
            MediaType::Anime => [
                'episodes' => $this->nullableCount($media['episodes'] ?? null, 'media.episodes'),
            ],
            MediaType::Manga => [
                'chapters' => $this->nullableCount($media['chapters'] ?? null, 'media.chapters'),
                'volumes' => $this->nullableCount($media['volumes'] ?? null, 'media.volumes'),
            ],
        };
    }

    /**
     * Read the volumes the account has read, which only a manga has. Its `progress` counts the chapters.
     *
     * @param  array<mixed>  $item
     * @return array<string, int|null>
     *
     * @throws ProviderException
     */
    private function volumesRead(array $item, MediaType $type): array
    {
        return match ($type) {
            MediaType::Anime => [],
            MediaType::Manga => ['progressVolumes' => $this->nullableCount($item['progressVolumes'] ?? null, 'progressVolumes')],
        };
    }

    /**
     * Read the custom lists the entry is in, which only a manga keeps.
     *
     * @param  array<mixed>  $item
     * @return array<string, array<string, bool>|null>
     *
     * @throws ProviderException
     */
    private function customLists(array $item, MediaType $type): array
    {
        return match ($type) {
            MediaType::Anime => [],
            MediaType::Manga => ['customLists' => $this->customListMemberships($item['customLists'] ?? null)],
        };
    }

    /**
     * Read the custom lists, AniList's map of the name of each custom list the account has to whether the entry is in it.
     * An account without custom lists has none.
     *
     * @return array<string, bool>|null
     *
     * @throws ProviderException
     */
    private function customListMemberships(mixed $lists): ?array
    {
        if ($lists === null) {
            return null;
        }

        if (! is_array($lists)) {
            throw $this->invalid('customLists');
        }

        foreach ($lists as $isIn) {
            if (! is_bool($isIn)) {
                throw $this->invalid('customLists');
            }
        }

        return $lists;
    }

    /**
     * @return array{romaji: string|null, english: string|null, native: string|null}
     *
     * @throws ProviderException
     */
    private function titles(mixed $titles): array
    {
        if ($titles !== null && ! is_array($titles)) {
            throw $this->invalid('media.title');
        }

        $read = fn (string $key): ?string => $this->blankToNull($this->nullableString($titles[$key] ?? null, "media.title.{$key}"));

        return ['romaji' => $read('romaji'), 'english' => $read('english'), 'native' => $read('native')];
    }

    /**
     * @return list<string>
     *
     * @throws ProviderException
     */
    private function synonyms(mixed $synonyms): array
    {
        if ($synonyms === null) {
            return [];
        }

        if (! is_array($synonyms) || ! array_is_list($synonyms)) {
            throw $this->invalid('media.synonyms');
        }

        foreach ($synonyms as $synonym) {
            if (! is_string($synonym)) {
                throw $this->invalid('media.synonyms');
            }
        }

        return $synonyms;
    }

    /**
     * Read the advanced scores, AniList's map of each scoring criterion to its score.
     *
     * @return array<string, int|float>|null
     *
     * @throws ProviderException
     */
    private function advancedScores(mixed $scores): ?array
    {
        if ($scores === null) {
            return null;
        }

        if (! is_array($scores)) {
            throw $this->invalid('advancedScores');
        }

        foreach ($scores as $score) {
            $this->number($score, 'advancedScores', null, false);
        }

        return $scores;
    }

    /**
     * Read a date that may stop at the month or the year.
     *
     * @throws ProviderException
     */
    private function date(mixed $value, string $field): ?string
    {
        if ($value === null) {
            return null;
        }

        $year = is_array($value) ? ($value['year'] ?? null) : false;
        $month = is_array($value) ? ($value['month'] ?? null) : null;
        $day = is_array($value) ? ($value['day'] ?? null) : null;

        foreach ([$year, $month, $day] as $part) {
            if ($part !== null && ! is_int($part)) {
                throw $this->invalid($field);
            }
        }

        if ($year === null && $month === null && $day === null) {
            return null;
        }

        if ($year === null || $year < 1 || $year > 9999
            || ($month === null && $day !== null)
            || ($month !== null && ($month < 1 || $month > 12))
            || ($day !== null && ! checkdate($month, $day, $year))) {
            throw $this->invalid($field);
        }

        return sprintf('%04d', $year).($month === null ? '' : sprintf('-%02d', $month)).($day === null ? '' : sprintf('-%02d', $day));
    }

    /**
     * @throws ProviderException
     */
    private function time(mixed $value, string $field): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! is_int($value) || $value < 0) {
            throw $this->invalid($field);
        }

        return CarbonImmutable::createFromTimestampUTC($value)->toIso8601String();
    }

    /**
     * Read a number that is at least 0 and, when there is a maximum, at most that.
     *
     * @throws ProviderException
     */
    private function number(mixed $value, string $field, ?int $maximum, bool $nullable = true): int|float|null
    {
        if ($value === null && $nullable) {
            return null;
        }

        if ((! is_int($value) && ! is_float($value)) || ! is_finite((float) $value) || $value < 0 || ($maximum !== null && $value > $maximum)) {
            throw $this->invalid($field);
        }

        return $value;
    }

    /**
     * @throws ProviderException
     */
    private function nullableCount(mixed $value, string $field): ?int
    {
        if ($value !== null && (! is_int($value) || $value < 0)) {
            throw $this->invalid($field);
        }

        return $value;
    }

    /**
     * @throws ProviderException
     */
    private function nullableString(mixed $value, string $field): ?string
    {
        if ($value !== null && ! is_string($value)) {
            throw $this->invalid($field);
        }

        return $value;
    }

    /**
     * @throws ProviderException
     */
    private function nullableBool(mixed $value, string $field): ?bool
    {
        if ($value !== null && ! is_bool($value)) {
            throw $this->invalid($field);
        }

        return $value;
    }

    private function blankToNull(?string $value): ?string
    {
        return $value === null || trim($value) === '' ? null : trim($value);
    }

    private function invalid(string $field): ProviderException
    {
        return new ProviderException("AniList returned a list entry with an invalid {$field}.");
    }
}
