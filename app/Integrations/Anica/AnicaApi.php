<?php

namespace App\Integrations\Anica;

use App\Integrations\Data\ProviderCredentials;
use App\Integrations\Exceptions\ProviderException;
use App\Integrations\Exceptions\ReauthorizationRequiredException;
use App\Integrations\RetryAfter;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/**
 * Authenticated read access to Anica's versioned REST API.
 *
 * Every request authenticates with the connection's own bearer token. Failures become sanitized
 * exceptions: their messages end up in synchronization history, so they never carry the token,
 * the URL or any part of a response body. Only a 200 response counts as a success.
 */
final readonly class AnicaApi
{
    /**
     * Seconds to wait for a connection to Anica.
     */
    private const CONNECT_TIMEOUT = 5;

    /**
     * Seconds to wait for a response, which allows for a full-size page of the list.
     */
    private const TIMEOUT = 30;

    /**
     * How many times one request is repeated after Anica answers 429 before giving up.
     */
    private const MAX_RATE_LIMIT_RETRIES = 3;

    /**
     * The longest Retry-After delay, in seconds, that is waited out instead of failing, so that a worker
     * is never held for long.
     */
    private const MAX_RETRY_DELAY = 120;

    /**
     * Seconds to wait after a 429 that names no usable delay.
     */
    private const DEFAULT_RETRY_DELAY = 5;

    /**
     * The scope that reading an account's data requires.
     */
    private const REQUIRED_SCOPE = 'account:read';

    public function __construct(private AnicaSettings $settings) {}

    /**
     * Send an authenticated GET request and return the decoded JSON object.
     *
     * A request is repeated only after a 429, once the delay in the Retry-After header (seconds) has
     * passed. It is safe to repeat because it only reads.
     *
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     *
     * @throws ReauthorizationRequiredException When Anica rejects the access token (401) or says it lacks a required scope (403).
     * @throws ProviderException When Anica cannot be reached, rejects the request as invalid (422), keeps
     *                           rate limiting it (429), answers with any other status than 200 or does not
     *                           return a JSON object.
     */
    public function get(string $path, ProviderCredentials $credentials, array $query = []): array
    {
        $response = $this->send($path, $credentials, $query);

        for ($retries = 0; $response->status() === 429; $retries++) {
            if ($retries >= self::MAX_RATE_LIMIT_RETRIES) {
                throw new ProviderException('Anica is rate limiting requests. Try again later.');
            }

            Sleep::for($this->retryDelay($response))->seconds();

            $response = $this->send($path, $credentials, $query);
        }

        return $this->decode($response);
    }

    /**
     * @param  array<string, mixed>  $query
     *
     * @throws ProviderException When Anica cannot be reached.
     */
    private function send(string $path, ProviderCredentials $credentials, array $query): Response
    {
        try {
            return Http::acceptJson()
                ->withToken($credentials->token)
                ->connectTimeout(self::CONNECT_TIMEOUT)
                ->timeout(self::TIMEOUT)
                ->get($this->settings->apiEndpoint($path), $query);
        } catch (ConnectionException) {
            throw new ProviderException('Anica could not be reached.');
        }
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ReauthorizationRequiredException
     * @throws ProviderException
     */
    private function decode(Response $response): array
    {
        if ($response->status() === 401) {
            throw new ReauthorizationRequiredException('Anica rejected the access token.');
        }

        if ($response->status() === 403) {
            throw new ReauthorizationRequiredException("Anica refused the request because the access token lacks the required scope ({$this->requiredScope($response)}). Authorize the account again.");
        }

        if ($response->status() === 422) {
            throw new ProviderException('Anica rejected the request as invalid (HTTP 422).');
        }

        if ($response->status() !== 200) {
            throw new ProviderException("Anica responded with HTTP {$response->status()}.");
        }

        $body = $response->json();

        if (! is_array($body) || array_is_list($body)) {
            throw new ProviderException('Anica returned a response that could not be read.');
        }

        return $body;
    }

    /**
     * Read how many seconds Anica asks to wait, from the Retry-After header as a number of seconds or an HTTP date.
     *
     * @throws ProviderException When the delay is longer than a backup waits for.
     */
    private function retryDelay(Response $response): int
    {
        $seconds = RetryAfter::seconds($response, self::DEFAULT_RETRY_DELAY);

        if ($seconds > self::MAX_RETRY_DELAY) {
            throw new ProviderException('Anica is rate limiting requests and asked for a longer wait than a backup holds for. Try again later.');
        }

        return $seconds;
    }

    /**
     * Read the scope a 403 names in its WWW-Authenticate header, which is only shown when it looks like one.
     */
    private function requiredScope(Response $response): string
    {
        $matched = preg_match('/\bscope="([A-Za-z0-9:_.\- ]{1,100})"/', $response->header('WWW-Authenticate'), $matches) === 1;
        $scope = $matched ? trim($matches[1]) : '';

        return $scope !== '' ? $scope : self::REQUIRED_SCOPE;
    }
}
