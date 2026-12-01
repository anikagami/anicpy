<?php

namespace Tests\Support;

use App\Backup\CanonicalEntry;
use App\Backup\CanonicalList;
use App\Backup\ListCanonicalizer;
use App\Backup\ListChanges;
use App\Integrations\Anica\AnicaEntryFormat;
use App\Integrations\Anica\AnicaEntryMapper;
use App\Integrations\Data\MediaEntry;
use App\Integrations\Data\MediaList;
use Carbon\CarbonImmutable;

/**
 * Builds canonical entries for tests, in Anica's record, which is the one the default test connection's provider uses.
 */
class CanonicalEntries
{
    /**
     * Get a canonical entry for an anime that is being watched, with its watched episodes, reminder and details.
     *
     * @param  array<string, mixed>  $overrides  The MediaEntry arguments to replace, by name.
     */
    public static function watching(array $overrides = []): CanonicalEntry
    {
        return (new ListCanonicalizer)->entry(new AnicaEntryFormat, self::animeEntry($overrides));
    }

    /**
     * Get the provider entry that watching() normalizes.
     *
     * @param  array<string, mixed>  $overrides  The MediaEntry arguments to replace, by name.
     */
    public static function animeEntry(array $overrides = []): MediaEntry
    {
        $values = array_merge([
            'providerMediaId' => '1',
            'title' => 'Cowboy Bebop',
            'status' => 'watching',
            'score' => 8.5,
            'episodesWatched' => 3,
            'episodesTotal' => 24,
            'startedAt' => CarbonImmutable::parse('2026-11-01', 'UTC'),
            'completedAt' => null,
            'notes' => 'Rewatching',
            'noteUpdatedAt' => '2026-11-27T08:53:35.578000Z',
            'watchedEpisodeNumbers' => [1, 2, 3],
            'reminder' => ['remind_at' => '2026-12-01T09:00:00.000000Z', 'when_finished' => false],
            'titleEnglish' => 'Cowboy Bebop (English)',
            'titleJapanese' => 'カウボーイビバップ',
            'type' => 'tv',
            'airingStatus' => 'finished',
            'isNsfw' => false,
            'anilistId' => '1',
            'myanimelistId' => '1',
            'reportedEpisodeCount' => 26,
        ], $overrides);

        return new MediaEntry($values['providerMediaId'], $values['title'], [
            'title_english' => $values['titleEnglish'],
            'title_japanese' => $values['titleJapanese'],
            'type' => $values['type'],
            'airing_status' => $values['airingStatus'],
            'is_nsfw' => $values['isNsfw'],
            'anilist_id' => $values['anilistId'],
            'myanimelist_id' => $values['myanimelistId'],
            'episodes_total' => $values['episodesTotal'],
            'reported_episode_count' => $values['reportedEpisodeCount'],
            'status' => $values['status'],
            'score' => $values['score'],
            'episodes_watched' => $values['episodesWatched'],
            'started_at' => $values['startedAt'],
            'completed_at' => $values['completedAt'],
            'watched_episode_numbers' => $values['watchedEpisodeNumbers'],
            'note' => ['body' => $values['notes'], 'updated_at' => $values['noteUpdatedAt']],
            'reminder' => $values['reminder'],
        ]);
    }

    /**
     * Get a list of two different entries: one being watched and one completed.
     */
    public static function populatedList(): MediaList
    {
        return new MediaList([
            self::animeEntry(['providerMediaId' => '1']),
            self::animeEntry([
                'providerMediaId' => '2',
                'title' => 'Trigun',
                'status' => 'completed',
                'score' => 9.25,
                'episodesWatched' => 26,
                'episodesTotal' => 26,
                'startedAt' => CarbonImmutable::parse('2026-01-05', 'UTC'),
                'completedAt' => CarbonImmutable::parse('2026-02-14', 'UTC'),
                'notes' => null,
                'noteUpdatedAt' => null,
                'watchedEpisodeNumbers' => [13, 15, 16],
                'reminder' => null,
                'titleEnglish' => null,
                'titleJapanese' => null,
                'isNsfw' => null,
                'anilistId' => null,
                'myanimelistId' => null,
                'reportedEpisodeCount' => null,
            ]),
        ]);
    }

    /**
     * Get a provider list of entries, each built like animeEntry() with the arguments given for it.
     *
     * @param  list<array<string, mixed>>  $entries  The MediaEntry arguments to replace for each entry, by name.
     */
    public static function animeListOf(array $entries): MediaList
    {
        return new MediaList(array_map(self::animeEntry(...), $entries));
    }

    /**
     * Get a canonical list of entries, each built like watching() with the arguments given for it.
     *
     * @param  list<array<string, mixed>>  $entries  The MediaEntry arguments to replace for each entry, by name.
     */
    public static function listOf(array $entries): CanonicalList
    {
        return (new ListCanonicalizer)->canonicalize(new AnicaEntryFormat, new MediaList(array_map(self::animeEntry(...), $entries)));
    }

    /**
     * Get the before and after values of the fields a single updated entry changed, by field name.
     *
     * @return array<string, array{before: mixed, after: mixed}>
     */
    public static function changedFields(ListChanges $changes): array
    {
        $fields = [];

        foreach ($changes->updated[0]->fields ?? [] as $change) {
            $fields[$change->field] = ['before' => $change->before, 'after' => $change->after];
        }

        return $fields;
    }

    /**
     * Get the canonical list a backup makes of entries as Anica returns them.
     *
     * @param  list<array<string, mixed>>  $items  Anica list entries, for example from AnicaFixtures::entryFor().
     */
    public static function fromAnica(array $items): CanonicalList
    {
        $mapper = app(AnicaEntryMapper::class);

        return (new ListCanonicalizer)->canonicalize(new AnicaEntryFormat, new MediaList(array_map($mapper->map(...), $items)));
    }
}
