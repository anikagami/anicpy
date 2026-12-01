<?php

namespace Tests\Support;

use Illuminate\Http\Client\Request;

/**
 * Loads Anica API response fixtures.
 */
class AnicaFixtures
{
    /**
     * Get the decoded first page of an account's list: one fully populated entry and pagination
     * counts that agree with it.
     *
     * @return array<string, mixed>
     */
    public static function listPage(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Fixtures/Anica/animelist-page.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * Get the entry of the fixture page.
     *
     * @return array<string, mixed>
     */
    public static function listEntry(): array
    {
        return self::listPage()['data'][0];
    }

    /**
     * Get the fixture entry for another anime, so that a list can hold many distinct entries.
     *
     * @param  array<string, mixed>  $overrides  Dotted paths to replace, for example ['status' => 'completed'].
     * @return array<string, mixed>
     */
    public static function entryFor(int $animeId, array $overrides = []): array
    {
        $entry = self::listEntry();
        $entry['anime']['id'] = $animeId;

        foreach ($overrides as $path => $value) {
            data_set($entry, $path, $value);
        }

        return $entry;
    }

    /**
     * Get one page of a list response whose pagination agrees with its arguments.
     *
     * @param  list<array<string, mixed>>  $entries  The entries on this page.
     * @param  int  $total  The number of entries in the whole list.
     * @param  array<string, mixed>  $meta  Values to replace in the pagination meta.
     * @param  array<string, mixed>  $links  Values to replace in the pagination links.
     * @return array<string, mixed>
     */
    public static function listResponse(array $entries, int $page = 1, int $lastPage = 1, ?int $total = null, array $meta = [], array $links = []): array
    {
        $path = 'https://api.default.test/v1/me/animelist';
        $total ??= count($entries);

        return [
            'data' => $entries,
            'links' => array_merge([
                'first' => "{$path}?page=1",
                'last' => "{$path}?page={$lastPage}",
                'prev' => $page > 1 ? $path.'?page='.($page - 1) : null,
                'next' => $page < $lastPage ? $path.'?page='.($page + 1) : null,
            ], $links),
            'meta' => array_merge([
                'current_page' => $page,
                'from' => $entries === [] ? null : 1,
                'last_page' => $lastPage,
                'path' => $path,
                'per_page' => 500,
                'to' => $entries === [] ? null : count($entries),
                'total' => $total,
            ], $meta),
        ];
    }

    /**
     * Get the query parameters of a recorded request.
     *
     * @return array<string, mixed>
     */
    public static function query(Request $request): array
    {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return $query;
    }

    /**
     * Get a successful response to a device code request.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function deviceCode(array $overrides = []): array
    {
        return array_merge([
            'device_code' => 'device-code-secret',
            'user_code' => 'ABCD-1234',
            'verification_uri' => 'https://issuer.configured.test/oauth2/device',
            'verification_uri_complete' => 'https://issuer.configured.test/oauth2/device?user_code=ABCD-1234',
            'expires_in' => 600,
            'interval' => 5,
        ], $overrides);
    }

    /**
     * Get a successful token response, as returned when a device code is approved or a refresh token is exchanged.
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
            'expires_in' => 604800,
        ], $overrides);
    }
}
