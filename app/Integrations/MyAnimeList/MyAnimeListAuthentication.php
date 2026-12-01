<?php

namespace App\Integrations\MyAnimeList;

use App\Integrations\Contracts\AuthorizationCodeProvider;
use App\Integrations\Contracts\RenewsCredentials;
use App\Integrations\Data\ProviderCredentials;
use App\Integrations\Enums\AuthenticationType;
use App\Integrations\Exceptions\ProviderException;
use App\Integrations\Exceptions\ReauthorizationRequiredException;
use App\Models\ProviderConfiguration;
use Carbon\CarbonImmutable;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use SensitiveParameter;

/**
 * MyAnimeList's authorization code flow.
 *
 * The client is the administrator's own: every installation brings its own MyAnimeList app, whose client ID, redirect
 * address and, for a "web" app, client secret the administrator enters in the application. They are kept on
 * MyAnimeList's shared provider configuration, the secret encrypted, and read whenever they are needed. An "other"
 * app is a public client and has no secret, so a secret is sent only when one is saved. The redirect address has to
 * match the one registered with MyAnimeList character for character. MyAnimeList only supports PKCE with the `plain`
 * method, where the challenge is the code verifier itself; S256 is rejected.
 *
 * No scope is asked for. Reading the list of the account that authorizes needs none, and the only scope MyAnimeList
 * has, `write:users`, would let this application change the list, which a backup never does.
 *
 * Access tokens last about a month and are renewed with the refresh token. Each successful renewal issues a new
 * refresh token and consumes the one it was given, so a renewal is never repeated for the same token. The expiry
 * MyAnimeList reports is not relied on to be exact, so a token is renewed a week before it, which also leaves several
 * backups to retry a renewal that failed before the token lapses.
 */
final readonly class MyAnimeListAuthentication implements AuthorizationCodeProvider, RenewsCredentials
{
    /**
     * The provider identifier stored on MyAnimeList connections.
     */
    public const PROVIDER = 'mal';

    private const AUTHORIZATION_URL = 'https://myanimelist.net/v1/oauth2/authorize';

    private const TOKEN_URL = 'https://myanimelist.net/v1/oauth2/token';

    /**
     * How long before its expiry an access token is renewed: a week.
     */
    private const RENEW_BEFORE_EXPIRY_SECONDS = 604800;

    /**
     * Seconds to wait for a connection to MyAnimeList.
     */
    private const CONNECT_TIMEOUT = 5;

    /**
     * Seconds to wait for a response.
     */
    private const TIMEOUT = 15;

    public function type(): AuthenticationType
    {
        return AuthenticationType::AuthorizationCode;
    }

    public function renewBeforeExpirySeconds(): int
    {
        return self::RENEW_BEFORE_EXPIRY_SECONDS;
    }

    /**
     * Build the address of MyAnimeList's authorization page.
     *
     * @throws ProviderException When the MyAnimeList app is not set up.
     */
    public function authorizationUrl(string $state, #[SensitiveParameter] string $codeVerifier): string
    {
        $client = $this->client();

        return self::AUTHORIZATION_URL.'?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $client->client_id,
            'state' => $state,
            'redirect_uri' => $client->callback_url,
            'code_challenge' => $codeVerifier,
            'code_challenge_method' => 'plain',
        ], encoding_type: PHP_QUERY_RFC3986);
    }

    /**
     * Exchange the code from the callback for the token pair.
     *
     * @throws ProviderException When MyAnimeList refuses the code, cannot be reached or answers incompletely, or the
     *                           MyAnimeList app is not set up.
     */
    public function exchangeCode(#[SensitiveParameter] string $code, #[SensitiveParameter] string $codeVerifier): ProviderCredentials
    {
        $client = $this->client();

        $data = [
            ...$this->clientCredentials($client),
            'grant_type' => 'authorization_code',
            'code' => $code,
            'code_verifier' => $codeVerifier,
            'redirect_uri' => $client->callback_url,
        ];

        try {
            $response = $this->send($data);
        } catch (ConnectionException) {
            throw new ProviderException('MyAnimeList could not be reached.');
        }

        if (! $response->successful()) {
            throw new ProviderException("MyAnimeList refused the authorization code ({$this->errorCode($response)}).");
        }

        return $this->credentialsFrom($response);
    }

    /**
     * Exchange the refresh token for a new token pair.
     *
     * The new pair replaces the old one: the refresh token that was sent is consumed. So whenever MyAnimeList may have
     * consumed the token without the new pair reaching us, the account needs a fresh authorization:
     *
     *  - MyAnimeList rejects the token as `invalid_grant`.
     *  - The request was in flight when the connection failed, so it is unknown whether MyAnimeList rotated it.
     *  - MyAnimeList answered with a success that cannot be read as a token pair.
     *
     * A failure before the request could reach MyAnimeList, or any other error, rejects the request without
     * judging the token, so the credentials stay untouched and renewal may be tried again later. That includes a
     * client ID or secret MyAnimeList does not accept, which a mistake in the saved app would cause for every account.
     * The caller serializes renewals per connection and stores the result before releasing its lock.
     *
     * @throws ReauthorizationRequiredException When the token was rejected or its fate is unknown.
     * @throws ProviderException When MyAnimeList cannot renew the credentials and they are untouched, or the
     *                           MyAnimeList app is not set up.
     */
    public function renew(ProviderCredentials $current): ProviderCredentials
    {
        $client = $this->client();

        $data = [
            ...$this->clientCredentials($client),
            'grant_type' => 'refresh_token',
            'refresh_token' => $current->refreshToken ?? '',
        ];

        try {
            $response = $this->send($data);
        } catch (ConnectionException $exception) {
            throw $exception->getPrevious() instanceof ConnectException
                ? new ProviderException('MyAnimeList could not be reached.')
                : new ReauthorizationRequiredException('The renewal of the credentials was interrupted, so it is unknown whether MyAnimeList replaced them. Authorize the account again.');
        }

        if ($response->successful()) {
            try {
                return $this->credentialsFrom($response);
            } catch (ProviderException) {
                throw new ReauthorizationRequiredException('MyAnimeList answered the renewal in a way that could not be read, so it is unknown whether it replaced the credentials. Authorize the account again.');
            }
        }

        if (in_array($response->status(), [400, 401], true) && $response->json('error') === 'invalid_grant') {
            throw new ReauthorizationRequiredException('MyAnimeList rejected the refresh token. Authorize the account again.');
        }

        throw new ProviderException("MyAnimeList could not renew the credentials ({$this->errorCode($response)}).");
    }

    /**
     * Send a form-encoded request to the token endpoint.
     *
     * Requests are never retried: a repeated token request could consume a code or credential twice.
     *
     * @param  array<string, string>  $data
     *
     * @throws ConnectionException
     */
    private function send(array $data): Response
    {
        return Http::asForm()
            ->acceptJson()
            ->connectTimeout(self::CONNECT_TIMEOUT)
            ->timeout(self::TIMEOUT)
            ->post(self::TOKEN_URL, $data);
    }

    /**
     * Read the token pair of a successful token response.
     *
     * The access token expires `expires_in` seconds after it was received, which is calculated here from the
     * moment of receipt because the response carries no absolute time. MyAnimeList reports no scopes.
     *
     * @throws ProviderException When the response is not a complete Bearer token pair.
     */
    private function credentialsFrom(Response $response): ProviderCredentials
    {
        $body = $response->json();

        $accessToken = $this->nonBlankString($body['access_token'] ?? null);
        $refreshToken = $this->nonBlankString($body['refresh_token'] ?? null);
        $expiresIn = $body['expires_in'] ?? null;
        $tokenType = $body['token_type'] ?? null;

        if (! is_string($tokenType) || strcasecmp($tokenType, 'Bearer') !== 0
            || $accessToken === null || $refreshToken === null || ! is_int($expiresIn) || $expiresIn < 1) {
            throw new ProviderException('MyAnimeList returned an incomplete token response.');
        }

        return new ProviderCredentials($accessToken, $refreshToken, CarbonImmutable::now()->addSeconds($expiresIn));
    }

    /**
     * Read the OAuth error code of a failed response, which is safe to show because only a short
     * lowercase identifier is accepted.
     */
    private function errorCode(Response $response): string
    {
        $code = $response->json('error');

        return is_string($code) && preg_match('/^[a-z_]{1,40}$/', $code) === 1 ? $code : "HTTP {$response->status()}";
    }

    private function nonBlankString(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    /**
     * Get the administrator's saved MyAnimeList app, read when it is used so that a change applies at once.
     *
     * @throws ProviderException When the app is not set up, or its secret can no longer be read.
     */
    private function client(): ProviderConfiguration
    {
        $client = ProviderConfiguration::query()->where('provider', self::PROVIDER)->first();

        if ($client === null || ! $client->isClientConfigured()) {
            throw new ProviderException('The MyAnimeList app is not set up: enter its details on the Connections page.');
        }

        return $client;
    }

    /**
     * Get what identifies the client in a token request: its ID, and its secret only when it has one, since a public
     * client has none.
     *
     * @return array<string, string>
     */
    private function clientCredentials(ProviderConfiguration $client): array
    {
        $credentials = ['client_id' => (string) $client->client_id];
        $secret = $client->client_secret;

        if ($secret !== null && $secret !== '') {
            $credentials['client_secret'] = $secret;
        }

        return $credentials;
    }
}
