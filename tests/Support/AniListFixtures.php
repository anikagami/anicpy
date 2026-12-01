<?php

namespace Tests\Support;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * Builds AniList API responses.
 */
class AniListFixtures
{
    /**
     * Get a successful token response, as returned when a code is exchanged.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function tokens(array $overrides = []): array
    {
        return array_merge([
            'token_type' => 'Bearer',
            'access_token' => 'access-token-1',
            'refresh_token' => 'ignored-refresh-token',
            'expires_in' => 31536000,
        ], $overrides);
    }

    /**
     * Get the response to the viewer query.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function viewer(array $overrides = []): array
    {
        return ['data' => ['Viewer' => array_merge(['id' => 4242, 'name' => 'akira'], $overrides)]];
    }

    /**
     * Get one fully populated list entry for an anime, as a list's `entries` hold it.
     *
     * @param  array<string, mixed>  $overrides  Dotted paths to replace, for example ['score' => 95].
     * @return array<string, mixed>
     */
    public static function entry(int $animeId = 1, array $overrides = []): array
    {
        $entry = [
            'status' => 'COMPLETED',
            'score' => 85,
            'progress' => 12,
            'repeat' => 1,
            'priority' => 2,
            'private' => false,
            'hiddenFromStatusLists' => false,
            'advancedScores' => ['Story' => 9, 'Characters' => 7.5, 'Visuals' => 0],
            'notes' => 'Loved it',
            'createdAt' => 1767607200,
            'updatedAt' => 1793527200,
            'startedAt' => ['year' => 2026, 'month' => 1, 'day' => 5],
            'completedAt' => ['year' => 2026, 'month' => 3, 'day' => null],
            'media' => [
                'id' => $animeId,
                'idMal' => $animeId + 1000,
                'title' => ['romaji' => "Anime {$animeId}", 'english' => "Anime {$animeId} English", 'native' => "アニメ {$animeId}"],
                'synonyms' => ["Anime {$animeId} Synonym"],
                'format' => 'TV',
                'episodes' => 12,
                'isAdult' => false,
            ],
        ];

        foreach ($overrides as $path => $value) {
            data_set($entry, $path, $value);
        }

        return $entry;
    }

    /**
     * Get one fully populated list entry for a manga, as a list's `entries` hold it.
     *
     * It is the anime entry with a manga's chapters and volumes in place of episodes, the volumes read, and the custom
     * lists it is in.
     *
     * @param  array<string, mixed>  $overrides  Dotted paths to replace, for example ['progressVolumes' => 3].
     * @return array<string, mixed>
     */
    public static function mangaEntry(int $mangaId = 1, array $overrides = []): array
    {
        $entry = self::entry($mangaId, [
            'status' => 'CURRENT',
            'progress' => 15,
            'media.title.romaji' => "Manga {$mangaId}",
            'media.title.english' => "Manga {$mangaId} English",
            'media.title.native' => "マンガ {$mangaId}",
            'media.synonyms' => ["Manga {$mangaId} Synonym"],
            'media.format' => 'MANGA',
        ]);

        unset($entry['media']['episodes']);

        $entry['progressVolumes'] = 2;
        $entry['customLists'] = ['Favorites' => true, 'Read later' => false, 'Art' => true];
        $entry['media']['chapters'] = 40;
        $entry['media']['volumes'] = 5;

        foreach ($overrides as $path => $value) {
            data_set($entry, $path, $value);
        }

        return $entry;
    }

    /**
     * Fake the GraphQL endpoint: the viewer query is answered with the profile and every list query with the next of
     * the chunks.
     *
     * @param  list<array<string, mixed>>  $chunks
     */
    public static function fakeChunks(array $chunks): void
    {
        Http::preventStrayRequests();
        Http::fake(['graphql.anilist.co' => function (Request $request) use (&$chunks) {
            return str_contains($request['query'], 'Viewer')
                ? Http::response(self::viewer())
                : Http::response(array_shift($chunks) ?? ['data' => null]);
        }]);
    }

    /**
     * Fake the GraphQL endpoint so that it answers one request after another with the given answers, and fails any
     * request beyond them.
     *
     * @param  list<array{0: array<string, mixed>, 1?: int, 2?: array<string, string>}|null>  $answers  The body, status and
     *                                                                                                  headers of each answer, or null for a request that does not get through.
     */
    public static function fakeAnswers(array $answers): void
    {
        $sequence = Http::sequence();

        foreach ($answers as $answer) {
            $answer === null ? $sequence->pushFailedConnection() : $sequence->push(...$answer);
        }

        Http::preventStrayRequests();
        Http::fake(['graphql.anilist.co' => $sequence]);
    }

    /**
     * Get one chunk of a list response, with its entries spread over the given lists.
     *
     * @param  list<list<array<string, mixed>>>  $lists  The entries of each list.
     * @return array<string, mixed>
     */
    public static function chunk(array $lists, bool $hasNextChunk = false): array
    {
        return ['data' => ['MediaListCollection' => [
            'hasNextChunk' => $hasNextChunk,
            'lists' => array_map(fn (array $entries): array => ['entries' => $entries], $lists),
        ]]];
    }
}
