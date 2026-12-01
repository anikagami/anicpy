<?php

namespace App\Integrations\AniList;

use App\Concerns\NormalizesEntryValues;
use App\Enums\MediaType;
use App\Integrations\Contracts\EntryFormat;
use App\Integrations\Enums\ListField;
use Illuminate\Support\Arr;
use InvalidArgumentException;

/**
 * The shape of an AniList list entry: one flat record that keeps the names of AniList's API.
 *
 * The record is an element of the list query's `entries` with its `media` (the anime or manga) laid side by side with
 * the account's own data. Each field keeps the name it has in the API, and nothing is renamed to match another
 * provider. The one exception is the titles, which are `titles` here and `title` in the API, because an export keeps
 * the title to display under `title` and a record never holds that name itself. An anime and a manga are the same
 * record, so one format serves both and is told which it is for. They
 * differ in what counts progress: an anime has episodes, and a manga has chapters and volumes, which readers follow
 * separately. `progress` counts the episodes or the chapters, and a manga's `progressVolumes` counts the volumes.
 *
 * What the account's lists are called is not kept. An anime does not keep which custom lists it is in either, and
 * that stays so because keeping them would change every anime record and so be a new canonical format version (see
 * ListCanonicalizer). A manga keeps the names of the custom lists it is in, so that a backup does not lose them.
 *
 * The account's own data takes part in change detection: the status, score, advanced scores, progress, rewatches,
 * priority, privacy, notes and dates, and for a manga the volumes read and the custom lists. The details of the
 * anime or manga and the times AniList added and last updated the entry are kept for display only, so that an edit at
 * AniList never creates a version by itself.
 *
 * Normalization:
 * - The score is on the 100 point scale, whichever scoring system the account uses, and 0, which AniList uses for no
 *   score, is no score here.
 * - The advanced scores are a map of criterion to score, sorted by criterion, and a criterion scored 0 is not scored.
 *   An entry without any advanced score has none.
 * - A date is kept as AniList's year, month and day written as one text. It may stop at the month or the year
 *   ("2017-05", "2017"), and a backup never invents the rest.
 * - A manga's custom lists are the names of the lists the entry is in, sorted, because the order AniList sends them in
 *   means nothing. An entry in none has an empty list.
 * - An empty text, such as a status or a note, is no text at all.
 */
final class AniListEntryFormat implements EntryFormat
{
    use NormalizesEntryValues;

    /**
     * @param  MediaType  $type  The kind of list the entries are in.
     */
    public function __construct(private readonly MediaType $type = MediaType::Anime) {}

    /**
     * Normalize an AniList record.
     *
     * @throws InvalidArgumentException When a date is not a date AniList writes or a score is not a number.
     */
    public function normalize(array $fields): array
    {
        return [
            'titles' => $this->titles($fields['titles'] ?? null),
            'synonyms' => $this->synonyms($fields['synonyms'] ?? []),
            'format' => $this->text($fields['format'] ?? null),
            ...$this->totals($fields),
            'idMal' => $this->nullableInt($fields['idMal'] ?? null),
            'isAdult' => $this->nullableBool($fields['isAdult'] ?? null),
            'status' => $this->text($fields['status'] ?? null),
            'score' => $this->score($fields['score'] ?? null),
            'progress' => (int) ($fields['progress'] ?? 0),
            ...$this->volumesRead($fields),
            'repeat' => $this->nullableInt($fields['repeat'] ?? null),
            'priority' => $this->nullableInt($fields['priority'] ?? null),
            'private' => $this->nullableBool($fields['private'] ?? null),
            'hiddenFromStatusLists' => $this->nullableBool($fields['hiddenFromStatusLists'] ?? null),
            ...$this->customLists($fields),
            'advancedScores' => $this->advancedScores($fields['advancedScores'] ?? null),
            'notes' => $this->text($fields['notes'] ?? null),
            'startedAt' => $this->date($fields['startedAt'] ?? null),
            'completedAt' => $this->date($fields['completedAt'] ?? null),
            'createdAt' => $this->text($fields['createdAt'] ?? null),
            'updatedAt' => $this->text($fields['updatedAt'] ?? null),
        ];
    }

    public function comparedFields(array $fields): array
    {
        return [
            'status' => $fields['status'],
            'score' => $fields['score'],
            'advancedScores' => $fields['advancedScores'],
            'progress' => $fields['progress'],
            'repeat' => $fields['repeat'],
            'priority' => $fields['priority'],
            'private' => $fields['private'],
            'hiddenFromStatusLists' => $fields['hiddenFromStatusLists'],
            'notes' => $fields['notes'],
            'startedAt' => $fields['startedAt'],
            'completedAt' => $fields['completedAt'],
            ...Arr::only($fields, $this->mangaOwnFields()),
        ];
    }

    /**
     * An anime counts episodes, which is `progress`. A manga counts chapters, which is `progress` too, and volumes.
     */
    public function path(ListField $field): ?string
    {
        $isManga = $this->type === MediaType::Manga;

        return match ($field) {
            ListField::Status => 'status',
            ListField::Score => 'score',
            ListField::EpisodesWatched => $isManga ? null : 'progress',
            ListField::EpisodesTotal => $isManga ? null : 'episodes',
            ListField::ChaptersRead => $isManga ? 'progress' : null,
            ListField::ChaptersTotal => $isManga ? 'chapters' : null,
            ListField::VolumesRead => $isManga ? 'progressVolumes' : null,
            ListField::VolumesTotal => $isManga ? 'volumes' : null,
            ListField::StartedAt => 'startedAt',
            ListField::CompletedAt => 'completedAt',
            ListField::Notes => 'notes',
        };
    }

    /**
     * The progress and the totals are list fields, which the list shows as progress, so they are not repeated here.
     */
    public function personalDetails(): array
    {
        $isManga = $this->type === MediaType::Manga;

        return [
            'advancedScores' => __('Advanced scores'),
            'repeat' => $isManga ? __('Rereads') : __('Rewatches'),
            'priority' => __('Priority'),
            'private' => __('Private'),
            'hiddenFromStatusLists' => __('Hidden from status lists'),
            ...($isManga ? ['customLists' => __('Custom lists')] : []),
        ];
    }

    public function mediaDetails(): array
    {
        return [
            'titles.romaji' => __('Romaji title'),
            'titles.english' => __('English title'),
            'titles.native' => __('Native title'),
            'synonyms' => __('Synonyms'),
            'format' => __('Type'),
            'isAdult' => __('Adult content'),
            'idMal' => __('MyAnimeList ID'),
            'createdAt' => __('Added on AniList'),
            'updatedAt' => __('Updated on AniList'),
        ];
    }

    /**
     * Get how many there are to go through: an anime's episodes, or a manga's chapters and volumes.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, int|null>
     */
    private function totals(array $fields): array
    {
        return match ($this->type) {
            MediaType::Anime => [
                'episodes' => $this->nullableInt($fields['episodes'] ?? null),
            ],
            MediaType::Manga => [
                'chapters' => $this->nullableInt($fields['chapters'] ?? null),
                'volumes' => $this->nullableInt($fields['volumes'] ?? null),
            ],
        };
    }

    /**
     * Get the volumes the account has read, which only a manga has.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, int>
     */
    private function volumesRead(array $fields): array
    {
        return match ($this->type) {
            MediaType::Anime => [],
            MediaType::Manga => ['progressVolumes' => (int) ($fields['progressVolumes'] ?? 0)],
        };
    }

    /**
     * Get the custom lists the entry is in, which only a manga keeps.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, list<string>>
     */
    private function customLists(array $fields): array
    {
        return match ($this->type) {
            MediaType::Anime => [],
            MediaType::Manga => ['customLists' => $this->listNames($fields['customLists'] ?? null)],
        };
    }

    /**
     * Get the names of the custom lists an entry is in as a set: sorted, because the order AniList sends them in
     * means nothing.
     *
     * AniList sends a map of each custom list's name to whether the entry is in it, and a record that was normalized
     * before holds the sorted names, which are accepted again as they are.
     *
     * @return list<string>
     */
    private function listNames(mixed $lists): array
    {
        $names = [];

        foreach (is_array($lists) ? $lists : [] as $name => $value) {
            if ($value === true) {
                $names[] = (string) $name;
            } elseif (is_string($value)) {
                $names[] = $value;
            }
        }

        $names = array_values(array_unique($names));

        sort($names, SORT_STRING);

        return $names;
    }

    /**
     * Get the fields that only a manga has and that are the account's own data.
     *
     * @return list<string>
     */
    private function mangaOwnFields(): array
    {
        return match ($this->type) {
            MediaType::Anime => [],
            MediaType::Manga => ['progressVolumes', 'customLists'],
        };
    }

    /**
     * @return array{romaji: string|null, english: string|null, native: string|null}
     */
    private function titles(mixed $titles): array
    {
        $titles = is_array($titles) ? $titles : [];

        return [
            'romaji' => $this->text($titles['romaji'] ?? null),
            'english' => $this->text($titles['english'] ?? null),
            'native' => $this->text($titles['native'] ?? null),
        ];
    }

    /**
     * @return list<string>
     */
    private function synonyms(mixed $synonyms): array
    {
        return array_values(array_filter(
            array_map(strval(...), array_values((array) $synonyms)),
            fn (string $synonym): bool => $synonym !== '',
        ));
    }

    /**
     * Get a score on the 100 point scale, where AniList's 0 is no score at all.
     *
     * @throws InvalidArgumentException
     */
    private function score(mixed $score): ?float
    {
        if ($score === null) {
            return null;
        }

        if (! is_numeric($score) || ! is_finite((float) $score)) {
            throw new InvalidArgumentException('A score must be a finite number.');
        }

        $score = round((float) $score, 2);

        return $score > 0 ? $score : null;
    }

    /**
     * Get the advanced scores sorted by criterion, leaving out the criteria that are not scored.
     *
     * @return array<string, float>|null
     *
     * @throws InvalidArgumentException
     */
    private function advancedScores(mixed $scores): ?array
    {
        if (! is_array($scores)) {
            return null;
        }

        $normalized = [];

        foreach ($scores as $criterion => $score) {
            if (! is_numeric($score) || ! is_finite((float) $score)) {
                throw new InvalidArgumentException('An advanced score must be a finite number.');
            }

            if (round((float) $score, 2) > 0) {
                $normalized[(string) $criterion] = round((float) $score, 2);
            }
        }

        ksort($normalized, SORT_STRING);

        return $normalized === [] ? null : $normalized;
    }

    /**
     * @throws InvalidArgumentException
     */
    private function date(mixed $date): ?string
    {
        if ($date === null) {
            return null;
        }

        if (is_string($date) && preg_match('/^\d{4}(?:-\d{2}(?:-\d{2})?)?$/', $date) === 1) {
            return $date;
        }

        throw new InvalidArgumentException('A date must be a year, a month or a calendar date.');
    }
}
