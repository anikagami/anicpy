<?php

namespace App\Integrations\MyAnimeList;

use App\Integrations\Data\ProviderCredentials;
use App\Integrations\Exceptions\ProviderException;
use App\Integrations\Exceptions\ReauthorizationRequiredException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Authenticated read access to MyAnimeList's REST API.
 *
 * Every request authenticates with the connection's own bearer token and only ever goes to MyAnimeList's API
 * address, never to an address taken from a response. Failures become sanitized exceptions: their messages end up in
 * synchronization history, so they never carry the token, the URL or any part of a response body. Only a 200 response
 * counts as a success.
 */
final readonly class MyAnimeListApi
{
    private const BASE_URL = 'https://api.myanimelist.net/v2';

    /**
     * Seconds to wait for a connection to MyAnimeList.
     */
    private const CONNECT_TIMEOUT = 5;

    /**
     * Seconds to wait for a response, which allows for a full-size page of the list.
     */
    private const TIMEOUT = 30;

    /**
     * Send an authenticated GET request and return the decoded JSON object.
     *
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     *
     * @throws ReauthorizationRequiredException When MyAnimeList rejects the access token (401).
     * @throws ProviderException When MyAnimeList cannot be reached, answers with any other status than 200 or does
     *                           not return a JSON object.
     */
    public function get(string $path, ProviderCredentials $credentials, array $query = []): array
    {
        try {
            $response = Http::acceptJson()
                ->withToken($credentials->token)
                ->connectTimeout(self::CONNECT_TIMEOUT)
                ->timeout(self::TIMEOUT)
                ->get(self::BASE_URL.'/'.ltrim($path, '/'), $query);
        } catch (ConnectionException) {
            throw new ProviderException('MyAnimeList could not be reached.');
        }

        if ($response->status() === 401) {
            throw new ReauthorizationRequiredException('MyAnimeList rejected the access token.');
        }

        if ($response->status() !== 200) {
            throw new ProviderException("MyAnimeList responded with HTTP {$response->status()}.");
        }

        $body = $response->json();

        if (! is_array($body) || array_is_list($body)) {
            throw new ProviderException('MyAnimeList returned a response that could not be read.');
        }

        return $body;
    }
}
