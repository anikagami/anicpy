<?php

namespace Tests\Support;

/**
 * Builds MyAnimeList API responses.
 */
class MyAnimeListFixtures
{
    /**
     * Get a successful token response, as returned when a code is exchanged or a refresh token is renewed.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function tokens(array $overrides = []): array
    {
        return array_merge([
            'token_type' => 'Bearer',
            'access_token' => 'access-token-1',
            'refresh_token' => 'refresh-token-1',
            'expires_in' => 2678400,
        ], $overrides);
    }

    /**
     * Get a profile response.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function profile(array $overrides = []): array
    {
        return array_merge(['id' => 4242, 'name' => 'akira', 'picture' => 'https://cdn.myanimelist.net/images/userimages/4242.jpg'], $overrides);
    }

    /**
     * Get one fully populated list entry for an anime, as `data` holds it.
     *
     * @param  array<string, mixed>  $overrides  Dotted paths to replace, for example ['list_status.score' => 9].
     * @return array<string, mixed>
     */
    public static function entry(int $animeId = 1, array $overrides = []): array
    {
        $entry = [
            'node' => [
                'id' => $animeId,
                'title' => "Anime {$animeId}",
                'main_picture' => ['medium' => 'https://cdn.myanimelist.net/images/anime/1/1.jpg'],
                'alternative_titles' => ['synonyms' => [], 'en' => "Anime {$animeId} English", 'ja' => "アニメ {$animeId}"],
                'media_type' => 'tv',
                'num_episodes' => 12,
                'status' => 'finished_airing',
                'nsfw' => 'white',
            ],
            'list_status' => [
                'status' => 'completed',
                'score' => 8,
                'num_episodes_watched' => 12,
                'is_rewatching' => false,
                'num_times_rewatched' => 1,
                'priority' => 2,
                'rewatch_value' => 4,
                'tags' => ['favorite', 'comfort'],
                'updated_at' => '2026-11-01T10:00:00+00:00',
                'start_date' => '2026-01-05',
                'finish_date' => '2026-03-20',
                'comments' => 'Loved it',
            ],
        ];

        foreach ($overrides as $path => $value) {
            data_set($entry, $path, $value);
        }

        return $entry;
    }

    /**
     * Get one fully populated list entry for a manga, as `data` holds it.
     *
     * @param  array<string, mixed>  $overrides  Dotted paths to replace, for example ['list_status.score' => 9].
     * @return array<string, mixed>
     */
    public static function mangaEntry(int $mangaId = 1, array $overrides = []): array
    {
        $entry = [
            'node' => [
                'id' => $mangaId,
                'title' => "Manga {$mangaId}",
                'main_picture' => ['medium' => 'https://cdn.myanimelist.net/images/manga/1/1.jpg'],
                'alternative_titles' => ['synonyms' => [], 'en' => "Manga {$mangaId} English", 'ja' => "マンガ {$mangaId}"],
                'media_type' => 'manga',
                'num_volumes' => 5,
                'num_chapters' => 40,
                'status' => 'finished',
                'nsfw' => 'white',
            ],
            'list_status' => [
                'status' => 'reading',
                'score' => 9,
                'num_volumes_read' => 2,
                'num_chapters_read' => 15,
                'is_rereading' => false,
                'num_times_reread' => 1,
                'priority' => 2,
                'reread_value' => 3,
                'tags' => ['favorite', 'art'],
                'updated_at' => '2026-11-01T10:00:00+00:00',
                'start_date' => '2026-02-01',
                'finish_date' => null,
                'comments' => 'Great art',
            ],
        ];

        foreach ($overrides as $path => $value) {
            data_set($entry, $path, $value);
        }

        return $entry;
    }

    /**
     * Get one page of a list response.
     *
     * @param  list<array<string, mixed>>  $entries
     * @param  int|null  $nextOffset  Where the next page starts, or null when this is the last page.
     * @param  string  $endpoint  The list the page belongs to, `animelist` or `mangalist`.
     * @return array<string, mixed>
     */
    public static function listPage(array $entries, ?int $nextOffset = null, string $endpoint = 'animelist'): array
    {
        return [
            'data' => $entries,
            'paging' => $nextOffset === null
                ? []
                : ['next' => "https://api.myanimelist.net/v2/users/@me/{$endpoint}?offset={$nextOffset}&limit=1000"],
        ];
    }
}
