<?php

namespace App\Integrations\MyAnimeList;

use App\Concerns\NormalizesEntryValues;
use InvalidArgumentException;

/**
 * The value rules of MyAnimeList's entry formats, which the anime list and the manga list share, on top of the rules
 * every provider shares (see NormalizesEntryValues).
 */
trait NormalizesMyAnimeListValues
{
    use NormalizesEntryValues;

    /**
     * Get a count in which MyAnimeList's 0 means that it does not know, as null.
     */
    private function knownCount(mixed $value): ?int
    {
        $count = $this->nullableInt($value);

        return $count === 0 ? null : $count;
    }

    /**
     * @return array{synonyms: list<string>, en: string|null, ja: string|null}|null
     */
    private function alternativeTitles(mixed $titles): ?array
    {
        if (! is_array($titles)) {
            return null;
        }

        return [
            'synonyms' => array_values(array_filter(
                array_map(strval(...), array_values((array) ($titles['synonyms'] ?? []))),
                fn (string $synonym): bool => $synonym !== '',
            )),
            'en' => $this->text($titles['en'] ?? null),
            'ja' => $this->text($titles['ja'] ?? null),
        ];
    }

    /**
     * Get the tags as a set: sorted, because the order MyAnimeList returns them in means nothing.
     *
     * @return list<string>
     */
    private function tags(mixed $tags): array
    {
        $tags = array_map(strval(...), array_values((array) $tags));

        sort($tags, SORT_STRING);

        return $tags;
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
