<?php

namespace App\Integrations\AniList;

use App\Integrations\Contracts\AuthorizationCodeProvider;
use App\Integrations\Data\ProviderCredentials;
use App\Integrations\Enums\AuthenticationType;
use App\Integrations\Exceptions\ProviderException;
use App\Models\ProviderConfiguration;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use SensitiveParameter;

/**
 * AniList's authorization code flow.
 *
 * The client is the administrator's own: every installation brings its own AniList client, whose client ID, client
 * secret and redirect address the administrator enters in the application. They are kept on AniList's shared provider
 * configuration, the secret encrypted, and read whenever they are needed. The client is always confidential, so a
 * client without a readable secret counts as not set up. The redirect address has to match the one registered with
 * AniList character for character.
 *
 * AniList has no PKCE and no scopes: the code verifier the application generates is not used, and a token can do
 * everything the account can, which is more than a backup ever does. Only the state, which the application checks when
 * the administrator returns, protects the round trip.
 *
 * Access tokens last a year and cannot be renewed. When one expires or is revoked the account has to be authorized
 * again, which the credential supplier asks for as soon as the expiry passes, as it does for any credentials that
 * cannot be renewed. The refresh token AniList's token response may carry is ignored, because there is nothing to
 * present it to.
 */
final readonly class AniListAuthentication implements AuthorizationCodeProvider
{
    /**
     * The provider identifier stored on AniList connections.
     */
    public const PROVIDER = 'anilist';

    private const AUTHORIZATION_URL = 'https://anilist.co/api/v2/oauth/authorize';

    private const TOKEN_URL = 'https://anilist.co/api/v2/oauth/token';

    /**
     * Seconds to wait for a connection to AniList.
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

    /**
     * Build the address of AniList's authorization page.
     *
     * @throws ProviderException When the AniList client is not set up.
     */
    public function authorizationUrl(string $state, #[SensitiveParameter] string $codeVerifier): string
    {
        $client = $this->client();

        return self::AUTHORIZATION_URL.'?'.http_build_query([
            'client_id' => $client->client_id,
            'redirect_uri' => $client->callback_url,
            'response_type' => 'code',
            'state' => $state,
        ], encoding_type: PHP_QUERY_RFC3986);
    }

    /**
     * Exchange the code from the callback for the access token.
     *
     * The code is single-use and the request is never retried, so a failed exchange needs a new authorization.
     *
     * @throws ProviderException When AniList refuses the code, cannot be reached or answers incompletely, or the
     *                           AniList client is not set up.
     */
    public function exchangeCode(#[SensitiveParameter] string $code, #[SensitiveParameter] string $codeVerifier): ProviderCredentials
    {
        $client = $this->client();

        try {
            $response = Http::asJson()
                ->acceptJson()
                ->connectTimeout(self::CONNECT_TIMEOUT)
                ->timeout(self::TIMEOUT)
                ->post(self::TOKEN_URL, [
                    'grant_type' => 'authorization_code',
                    'client_id' => (string) $client->client_id,
                    'client_secret' => (string) $client->client_secret,
                    'redirect_uri' => $client->callback_url,
                    'code' => $code,
                ]);
        } catch (ConnectionException) {
            throw new ProviderException('AniList could not be reached.');
        }

        if (! $response->successful()) {
            throw new ProviderException("AniList refused the authorization code ({$this->errorCode($response)}).");
        }

        return $this->credentialsFrom($response);
    }

    /**
     * Read the access token of a successful token response.
     *
     * The token expires `expires_in` seconds after it was received, which is calculated here from the moment of
     * receipt because the response carries no absolute time. AniList reports no scopes.
     *
     * @throws ProviderException When the response is not a complete Bearer token.
     */
    private function credentialsFrom(Response $response): ProviderCredentials
    {
        $body = $response->json();

        $accessToken = is_array($body) ? ($body['access_token'] ?? null) : null;
        $expiresIn = is_array($body) ? ($body['expires_in'] ?? null) : null;
        $tokenType = is_array($body) ? ($body['token_type'] ?? null) : null;

        if (! is_string($tokenType) || strcasecmp($tokenType, 'Bearer') !== 0
            || ! is_string($accessToken) || trim($accessToken) === '' || ! is_int($expiresIn) || $expiresIn < 1) {
            throw new ProviderException('AniList returned an incomplete token response.');
        }

        return new ProviderCredentials($accessToken, null, CarbonImmutable::now()->addSeconds($expiresIn));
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

    /**
     * Get the administrator's saved AniList client, read when it is used so that a change applies at once.
     *
     * @throws ProviderException When the client is not set up, or its secret is missing or can no longer be read.
     */
    private function client(): ProviderConfiguration
    {
        $client = ProviderConfiguration::query()->where('provider', self::PROVIDER)->first();

        if ($client === null || ! $client->isClientConfigured() || ! $client->hasClientSecret()) {
            throw new ProviderException('The AniList client is not set up: enter its details on the Connections page.');
        }

        return $client;
    }
}
