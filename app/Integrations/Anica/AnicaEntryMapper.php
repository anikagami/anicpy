<?php

namespace App\Integrations\Anica;

use App\Integrations\Data\MediaEntry;
use App\Integrations\Exceptions\ProviderException;
use Carbon\CarbonImmutable;

/**
 * Maps one element of the `data` array of Anica's list endpoint to an entry in Anica's own record (see AnicaEntryFormat).
 *
 * The entry becomes one flat record. The account's own data takes part in change detection: the status, watch
 * dates, watched episode count and numbers (the count is what progress shows, and the numbers say which episodes
 * those were), reminder and note body. The anime's own details and the note's edit timestamp are kept for display
 * and never compared. Anica's list carries no personal score, so the score stays null.
 *
 * An entry that does not have the expected shape is rejected as a whole. A response is never repaired
 * or partly accepted, because a silently altered entry would be recorded as a real change.
 */
final class AnicaEntryMapper
{
    /**
     * Map one list entry.
     *
     * The total episode count is `anime.episode_count`, the number of episodes Anica has in its database,
     * and stays null when Anica has no count. `anime.reported_ep_count` is a different figure and is only
     * kept as its own field, never used as the total.
     *
     * @throws ProviderException When the entry is missing required data or holds a value of the wrong type.
     */
    public function map(mixed $item): MediaEntry
    {
        if (! is_array($item)) {
            throw $this->invalid('entry');
        }

        $anime = $item['anime'] ?? null;

        if (! is_array($anime)) {
            throw $this->invalid('anime');
        }

        $animeId = $this->animeId($anime['id'] ?? null);
        $titles = $this->titles($anime['title'] ?? null);
        $note = $this->note($item['note'] ?? null);
        $externalIds = $this->externalIds($anime['external_ids'] ?? null);

        return new MediaEntry(
            providerMediaId: $animeId,
            title: $this->displayTitle($titles, $animeId),
            fields: [
                'title_english' => $titles['en'],
                'title_japanese' => $titles['jp'],
                'type' => $this->nullableString($anime['type'] ?? null, 'anime.type'),
                'airing_status' => $this->nullableString($anime['status'] ?? null, 'anime.status'),
                'is_nsfw' => $this->nullableBool($anime['is_nsfw'] ?? null, 'anime.is_nsfw'),
                'anilist_id' => $externalIds['anilist'] === null ? null : (string) $externalIds['anilist'],
                'myanimelist_id' => $externalIds['myanimelist'] === null ? null : (string) $externalIds['myanimelist'],
                'episodes_total' => $this->nullableCount($anime['episode_count'] ?? null, 'anime.episode_count'),
                'reported_episode_count' => $this->nullableCount($anime['reported_ep_count'] ?? null, 'anime.reported_ep_count'),
                'status' => $this->nullableString($item['status'] ?? null, 'status'),
                'score' => null,
                'episodes_watched' => $this->count($item['watched_episodes'] ?? null, 'watched_episodes'),
                'started_at' => $this->date($item['started_watching_on'] ?? null, 'started_watching_on'),
                'completed_at' => $this->date($item['completed_watching_on'] ?? null, 'completed_watching_on'),
                'watched_episode_numbers' => $this->episodeNumbers($item['watched_episode_numbers'] ?? []),
                'note' => $note === null ? null : [
                    'body' => $this->nullableString($note['body'] ?? null, 'note.body'),
                    'updated_at' => $this->nullableString($note['updated_at'] ?? null, 'note.updated_at'),
                ],
                'reminder' => $this->reminder($item['reminder'] ?? null),
            ],
        );
    }

    /**
     * @throws ProviderException
     */
    private function animeId(mixed $value): string
    {
        if (is_int($value) || (is_string($value) && trim($value) !== '')) {
            return (string) $value;
        }

        throw $this->invalid('anime.id');
    }

    /**
     * @return array{ro: string|null, en: string|null, jp: string|null}
     *
     * @throws ProviderException
     */
    private function titles(mixed $value): array
    {
        if ($value !== null && ! is_array($value)) {
            throw $this->invalid('anime.title');
        }

        return [
            'ro' => $this->nullableString($value['ro'] ?? null, 'anime.title.ro'),
            'en' => $this->nullableString($value['en'] ?? null, 'anime.title.en'),
            'jp' => $this->nullableString($value['jp'] ?? null, 'anime.title.jp'),
        ];
    }

    /**
     * Choose the first available romanized, English or Japanese title, then the anime ID.
     *
     * @param  array{ro: string|null, en: string|null, jp: string|null}  $titles
     */
    private function displayTitle(array $titles, string $animeId): string
    {
        foreach ([$titles['ro'], $titles['en'], $titles['jp']] as $title) {
            if ($title !== null && trim($title) !== '') {
                return trim($title);
            }
        }

        return $animeId;
    }

    /**
     * @return array{myanimelist: int|string|null, anilist: int|string|null}
     *
     * @throws ProviderException
     */
    private function externalIds(mixed $value): array
    {
        if ($value !== null && ! is_array($value)) {
            throw $this->invalid('anime.external_ids');
        }

        $ids = [];

        foreach (['myanimelist', 'anilist'] as $service) {
            $id = $value[$service] ?? null;

            if ($id !== null && ! is_int($id) && ! is_string($id)) {
                throw $this->invalid("anime.external_ids.{$service}");
            }

            $ids[$service] = $id;
        }

        return $ids;
    }

    /**
     * Read which episodes were watched, sorted so that the order they arrive in carries no meaning.
     *
     * These are the episode numbers themselves, not a position or a count. They need not start at 1 or run
     * in sequence: a later season can be numbered from 13, and a viewer can have watched episodes 1, 3 and 7
     * only. They are preserved exactly and compared, so a different episode is a change even when the number
     * of watched episodes is the same. How many were watched is the separate `watched_episodes` count.
     *
     * @return list<int>
     *
     * @throws ProviderException
     */
    private function episodeNumbers(mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw $this->invalid('watched_episode_numbers');
        }

        foreach ($value as $number) {
            if (! is_int($number)) {
                throw $this->invalid('watched_episode_numbers');
            }
        }

        sort($value, SORT_NUMERIC);

        return $value;
    }

    /**
     * @return array{remind_at: string|null, when_finished: bool}|null
     *
     * @throws ProviderException
     */
    private function reminder(mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }

        if (! is_array($value)) {
            throw $this->invalid('reminder');
        }

        return [
            'remind_at' => $this->nullableString($value['remind_at'] ?? null, 'reminder.remind_at'),
            'when_finished' => $this->nullableBool($value['when_finished'] ?? false, 'reminder.when_finished') ?? false,
        ];
    }

    /**
     * @return array<string, mixed>|null
     *
     * @throws ProviderException
     */
    private function note(mixed $value): ?array
    {
        if ($value !== null && ! is_array($value)) {
            throw $this->invalid('note');
        }

        return $value;
    }

    /**
     * Read a calendar date as Y-m-d, ignoring any time of day, so that the day the administrator recorded never shifts.
     *
     * @throws ProviderException
     */
    private function date(mixed $value, string $field): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value) && preg_match('/^(\d{4}-\d{2}-\d{2})(?:[T ]|$)/', $value, $matches) === 1) {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $matches[1], 'UTC');

            if ($date instanceof CarbonImmutable && $date->format('Y-m-d') === $matches[1]) {
                return $matches[1];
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
        return new ProviderException("Anica returned a list entry with an invalid {$field}.");
    }
}
