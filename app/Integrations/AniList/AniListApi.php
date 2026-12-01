<?php

namespace App\Integrations\AniList;

use App\Integrations\Data\ProviderCredentials;
use App\Integrations\Exceptions\ProviderException;
use App\Integrations\Exceptions\ReauthorizationRequiredException;
use App\Integrations\RetryAfter;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use stdClass;

/**
 * Authenticated read access to AniList's GraphQL API.
 *
 * Every request authenticates with the connection's own bearer token and only ever goes to AniList's single GraphQL
 * address. Failures become sanitized exceptions: their messages end up in synchronization history, so they never carry
 * the token, the URL or any part of a response body, GraphQL error messages included. AniList reports most errors as
 * a GraphQL `errors` array, sometimes on a response with a status other than 200, so the body is read before the
 * status is judged.
 *
 * A request is repeated when AniList could not be reached, answers with a server error (5xx), or limits the rate of
 * requests (429). It is safe to repeat because every query only reads. A rate limit is waited out for as long as
 * AniList asks in its Retry-After header, and the other failures after a short pause that grows. Nothing else is
 * repeated: a rejected token, an invalid query and a response that was read are answers, not accidents.
 */
final readonly class AniListApi
{
    private const URL = 'https://graphql.anilist.co';

    /**
     * Seconds to wait for a connection to AniList.
     */
    private const CONNECT_TIMEOUT = 5;

    /**
     * Seconds to wait for a response, which allows for a full chunk of the list.
     */
    private const TIMEOUT = 30;

    /**
     * How many times one request is made at most, the first time included.
     */
    private const MAX_ATTEMPTS = 3;

    /**
     * Seconds to wait before each repetition of a request that failed for a reason other than the rate limit.
     *
     * @var list<int>
     */
    private const BACKOFF_SECONDS = [2, 5];

    /**
     * Seconds to wait after a 429 that names no usable delay, which is the minute AniList counts requests in.
     */
    private const DEFAULT_RETRY_DELAY = 60;

    /**
     * The longest Retry-After delay, in seconds, that is waited out instead of failing, so that a worker is never held
     * for long. AniList asks for a minute.
     */
    private const MAX_RETRY_DELAY = 90;

    /**
     * Run a GraphQL query and return its `data`.
     *
     * @param  array<string, mixed>  $variables
     * @param  CarbonInterface|null  $giveUpAt  When the caller has to be done. A request is not repeated when waiting for
     *                                          it would pass this time, so that waiting never outlasts the backup.
     * @return array<string, mixed>
     *
     * @throws ReauthorizationRequiredException When AniList rejects the access token.
     * @throws ProviderException When AniList cannot be reached, limits the rate of requests, reports an error or
     *                           does not return a GraphQL result, and repeating the request did not help.
     */
    public function query(string $query, array $variables, ProviderCredentials $credentials, ?CarbonInterface $giveUpAt = null): array
    {
        for ($attempt = 1; ; $attempt++) {
            $response = $this->send($query, $variables, $credentials);

            if (! $this->isWorthRepeating($response) || $attempt >= self::MAX_ATTEMPTS) {
                break;
            }

            $delay = $this->delayBefore($response, $attempt);

            if ($giveUpAt !== null && now()->addSeconds($delay)->greaterThanOrEqualTo($giveUpAt)) {
                break;
            }

            Sleep::for($delay)->seconds();
        }

        return $this->decode($response);
    }

    /**
     * Send a request, or get nothing when AniList could not be reached.
     *
     * @param  array<string, mixed>  $variables
     */
    private function send(string $query, array $variables, ProviderCredentials $credentials): ?Response
    {
        try {
            return Http::acceptJson()
                ->asJson()
                ->withToken($credentials->token)
                ->connectTimeout(self::CONNECT_TIMEOUT)
                ->timeout(self::TIMEOUT)
                ->post(self::URL, ['query' => $query, 'variables' => $variables === [] ? new stdClass : $variables]);
        } catch (ConnectionException) {
            return null;
        }
    }

    /**
     * Determine whether a request that got this response is worth making again: AniList could not be reached, answered
     * with a server error or limited the rate of requests. A response that says the token is rejected is not.
     */
    private function isWorthRepeating(?Response $response): bool
    {
        if ($response === null) {
            return true;
        }

        if ($response->status() === 401 || $this->rejectsToken($this->errorsOf($response))) {
            return false;
        }

        return $response->status() === 429 || $response->status() >= 500;
    }

    /**
     * Get how many seconds to wait before the request is made again.
     *
     * @throws ProviderException When AniList asks for a longer wait than a backup holds for.
     */
    private function delayBefore(?Response $response, int $attempt): int
    {
        if ($response === null || $response->status() !== 429) {
            return self::BACKOFF_SECONDS[min($attempt, count(self::BACKOFF_SECONDS)) - 1];
        }

        $seconds = RetryAfter::seconds($response, self::DEFAULT_RETRY_DELAY);

        if ($seconds > self::MAX_RETRY_DELAY) {
            throw new ProviderException('AniList is limiting the rate of requests and asked for a longer wait than a backup holds for. Try again later.');
        }

        return $seconds;
    }

    /**
     * Read the answer to a request.
     *
     * @return array<string, mixed>
     *
     * @throws ReauthorizationRequiredException
     * @throws ProviderException
     */
    private function decode(?Response $response): array
    {
        if ($response === null) {
            throw new ProviderException('AniList could not be reached.');
        }

        $errors = $this->errorsOf($response);

        if ($response->status() === 401 || $this->rejectsToken($errors)) {
            throw new ReauthorizationRequiredException('AniList rejected the access token.');
        }

        if ($response->status() === 429) {
            throw new ProviderException('AniList is limiting the rate of requests. Try again in a minute.');
        }

        if ($response->status() !== 200) {
            throw new ProviderException("AniList responded with HTTP {$response->status()}.");
        }

        if (is_array($errors) && $errors !== []) {
            throw new ProviderException('AniList reported an error for the request.');
        }

        $body = $response->json();
        $data = is_array($body) ? ($body['data'] ?? null) : null;

        if (! is_array($data)) {
            throw new ProviderException('AniList returned a response that could not be read.');
        }

        return $data;
    }

    /**
     * Get the GraphQL errors of a response, if it has any.
     */
    private function errorsOf(Response $response): mixed
    {
        $body = $response->json();

        return is_array($body) ? ($body['errors'] ?? null) : null;
    }

    /**
     * Determine whether the errors of a response say that the access token is not accepted, whatever the HTTP status.
     */
    private function rejectsToken(mixed $errors): bool
    {
        if (! is_array($errors)) {
            return false;
        }

        foreach ($errors as $error) {
            if (! is_array($error)) {
                continue;
            }

            $message = $error['message'] ?? null;

            if (($error['status'] ?? null) === 401
                || (is_string($message) && preg_match('/^(invalid token|unauthorized)/i', $message) === 1)) {
                return true;
            }
        }

        return false;
    }
}
