<?php

namespace App\Integrations\MyAnimeList;

use App\Integrations\Exceptions\ProviderException;
use Carbon\CarbonImmutable;

/**
 * Reads the values of an element of MyAnimeList's list endpoints, which the anime list and the manga list share: the
 * ID, the counts, the texts, the dates and the alternative titles.
 *
 * Every reader rejects a value of the wrong type instead of repairing it, because a silently altered entry would be
 * recorded as a real change.
 */
trait ReadsMyAnimeListValues
{
    /**
     * @return array{synonyms: list<string>, en: string|null, ja: string|null}|null
     *
     * @throws ProviderException
     */
    private function alternativeTitles(mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }

        if (! is_array($value)) {
            throw $this->invalid('alternative_titles');
        }

        return [
            'synonyms' => $this->strings($value['synonyms'] ?? [], 'alternative_titles.synonyms'),
            'en' => $this->nullableString($value['en'] ?? null, 'alternative_titles.en'),
            'ja' => $this->nullableString($value['ja'] ?? null, 'alternative_titles.ja'),
        ];
    }

    /**
     * @return list<string>
     *
     * @throws ProviderException
     */
    private function strings(mixed $value, string $field): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw $this->invalid($field);
        }

        foreach ($value as $item) {
            if (! is_string($item)) {
                throw $this->invalid($field);
            }
        }

        return $value;
    }

    /**
     * Read the ID of the anime or manga.
     *
     * @throws ProviderException
     */
    private function mediaId(mixed $value): string
    {
        if (is_int($value) || (is_string($value) && trim($value) !== '')) {
            return (string) $value;
        }

        throw $this->invalid('id');
    }

    /**
     * Read a date that may stop at the month or the year, as MyAnimeList wrote it.
     *
     * @throws ProviderException
     */
    private function date(mixed $value, string $field): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value) && preg_match('/^(\d{4})(?:-(\d{2})(?:-(\d{2}))?)?$/', $value, $matches) === 1) {
            $day = sprintf('%s-%s-%s', $matches[1], $matches[2] ?? '01', $matches[3] ?? '01');
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $day, 'UTC');

            if ($date instanceof CarbonImmutable && $date->format('Y-m-d') === $day) {
                return $value;
            }
        }

        throw $this->invalid($field);
    }

    /**
     * @throws ProviderException
     */
    private function count(mixed $value, string $field): int
    {
        if (! is_int($value) || $value < 0) {
            throw $this->invalid($field);
        }

        return $value;
    }

    /**
     * @throws ProviderException
     */
    private function nullableCount(mixed $value, string $field): ?int
    {
        return $value === null ? null : $this->count($value, $field);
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

    private function invalid(string $field): ProviderException
    {
        return new ProviderException("MyAnimeList returned a list entry with an invalid {$field}.");
    }
}
