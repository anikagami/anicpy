<?php

namespace App\Integrations\Anica;

use App\Integrations\Contracts\DeviceOAuthProvider;
use App\Integrations\Contracts\RenewsCredentials;
use App\Integrations\Data\DeviceAuthorizationGrant;
use App\Integrations\Data\DevicePollResult;
use App\Integrations\Data\ProviderCredentials;
use App\Integrations\Enums\AuthenticationType;
use App\Integrations\Exceptions\ProviderException;
use App\Integrations\Exceptions\ReauthorizationRequiredException;
use Carbon\CarbonImmutable;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use SensitiveParameter;

/**
 * Anica's Device OAuth flow.
 *
 * The backup application is a public client with one pinned client ID shared by every account and
 * environment, so a request never carries a client secret. Each account approves the client separately
 * in the browser and receives its own token pair. Every method performs exactly one request and never
 * sleeps or loops: the application owns the polling interval and expiration.
 *
 * Access tokens are renewed with the refresh token. Each successful renewal issues a new refresh token
 * (valid for 90 days) and consumes the one it was given, so a renewal is never repeated for the same token.
 */
final readonly class AnicaAuthentication implements DeviceOAuthProvider, RenewsCredentials
{
    /**
     * The scope every backup needs, to read the account's list.
     */
    private const BACKUP_SCOPE = 'account:read';

    /**
     * The scope that lets an installation report how its backups went, which Anica calls `anicpy:status`.
     */
    public const STATUS_SCOPE = 'anicpy:status';

    /**
     * The scopes a new authorization asks for, always the full set that Anica's client may ask for.
     *
     * All of a person's installations share one connection to Anica, and approving a code replaces that connection's
     * scopes. An authorization that asked for fewer would narrow it, and Anica would revoke the tokens of every
     * installation. So every authorization asks for the identical set, whether or not reporting is turned on.
     *
     * An account that was authorized before `anicpy:status` was asked for keeps the scopes it was granted, since
     * renewing its tokens never changes them.
     *
     * @var list<string>
     */
    private const SCOPES = ['public:read', self::BACKUP_SCOPE, self::STATUS_SCOPE];

    /**
     * The grant type that exchanges an approved device code for tokens.
     */
    private const DEVICE_CODE_GRANT = 'urn:ietf:params:oauth:grant-type:device_code';

    /**
     * The grant type that exchanges a refresh token for a new token pair.
     */
    private const REFRESH_GRANT = 'refresh_token';

    /**
     * Seconds to wait for a connection to Anica.
     */
    private const CONNECT_TIMEOUT = 5;

    /**
     * Seconds to wait for a response.
     */
    private const TIMEOUT = 15;

    public function __construct(private AnicaSettings $settings) {}

    public function type(): AuthenticationType
    {
        return AuthenticationType::DeviceOAuth;
    }

    /**
     * Anica's expiry is exact, so a token is only renewed when it is about to lapse.
     */
    public function renewBeforeExpirySeconds(): int
    {
        return 0;
    }

    /**
     * Request a device code for the `public:read`, `account:read` and `anicpy:status` scopes.
     *
     * The optional `resource` parameter is omitted: without it the token is not bound to a single target.
     *
     * Pairing records the provider's shared configuration, so the preconfigured Anica row is
     * restored first in case it was removed or edited.
     *
     * @throws ProviderException When Anica refuses the request, cannot be reached or answers incompletely.
     */
    public function requestDeviceAuthorization(): DeviceAuthorizationGrant
    {
        $this->settings->providerConfiguration();

        $response = $this->postForm('oauth2/device/code', [
            'client_id' => AnicaSettings::CLIENT_ID,
            'scope' => implode(' ', self::SCOPES),
        ]);

        if (! $response->successful()) {
            throw new ProviderException("Anica refused the device authorization request ({$this->errorCode($response)}).");
        }

        $body = $response->json();

        $deviceCode = $this->nonBlankString($body['device_code'] ?? null);
        $userCode = $this->nonBlankString($body['user_code'] ?? null);
        $verificationUri = $this->nonBlankString($body['verification_uri'] ?? null);
        $verificationUriComplete = $this->nonBlankString($body['verification_uri_complete'] ?? null);
        $expiresIn = $body['expires_in'] ?? null;
        $interval = $body['interval'] ?? null;

        if ($deviceCode === null || $userCode === null || $verificationUri === null
            || ! is_int($expiresIn) || $expiresIn < 1 || ! is_int($interval) || $interval < 1) {
            throw new ProviderException('Anica returned an incomplete device authorization.');
        }

        return new DeviceAuthorizationGrant($deviceCode, $userCode, $verificationUri, $verificationUriComplete, $expiresIn, $interval);
    }

    /**
     * Poll once for the outcome of the pairing request.
     *
     * Anica reports the outcomes of an unfinished or ended pairing as OAuth errors on a 400 or 401
     * response, which are normal results here: `authorization_pending` (keep waiting), `slow_down`
     * (wait longer), `access_denied` (the administrator denied it) and `expired_token` or `invalid_grant`
     * (the session is over). Approval returns the token pair. Anything else leaves the session intact.
     *
     * @throws ProviderException When Anica cannot be reached or answers unexpectedly.
     */
    public function pollDeviceAuthorization(#[SensitiveParameter] string $deviceCode): DevicePollResult
    {
        $response = $this->postForm('oauth2/token', [
            'grant_type' => self::DEVICE_CODE_GRANT,
            'client_id' => AnicaSettings::CLIENT_ID,
            'device_code' => $deviceCode,
        ]);

        if ($response->successful()) {
            return DevicePollResult::approved($this->credentialsFrom($response));
        }

        if (in_array($response->status(), [400, 401], true)) {
            $outcome = match ($response->json('error')) {
                'authorization_pending' => DevicePollResult::pending(),
                'slow_down' => DevicePollResult::slowDown(),
                'access_denied' => DevicePollResult::denied(),
                'expired_token', 'invalid_grant' => DevicePollResult::expired(),
                default => null,
            };

            if ($outcome !== null) {
                return $outcome;
            }
        }

        throw new ProviderException("Anica could not complete the pairing check ({$this->errorCode($response)}).");
    }

    /**
     * Exchange the refresh token for a new token pair.
     *
     * The new pair replaces the old one: the refresh token that was sent is consumed, and presenting a
     * consumed refresh token again revokes the whole token chain. So whenever Anica may have consumed the
     * token without the new pair reaching us, the account needs a fresh device authorization:
     *
     *  - Anica rejects the token as `invalid_grant`.
     *  - The request was in flight when the connection failed, so it is unknown whether Anica rotated it.
     *  - Anica answered with a success that cannot be read as a token pair.
     *
     * A failure before the request could reach Anica, or an error that rejects the request without
     * judging the token, leaves the credentials untouched and may be tried again later (never by retrying
     * within the same run). The caller serializes renewals per connection and stores the result before
     * releasing its lock.
     *
     * @throws ReauthorizationRequiredException When the token was rejected or its fate is unknown.
     * @throws ProviderException When Anica cannot renew the credentials and they are untouched.
     */
    public function renew(ProviderCredentials $current): ProviderCredentials
    {
        try {
            $response = $this->send('oauth2/token', [
                'grant_type' => self::REFRESH_GRANT,
                'client_id' => AnicaSettings::CLIENT_ID,
                'refresh_token' => $current->refreshToken ?? '',
            ]);
        } catch (ConnectionException $exception) {
            throw $this->mayHaveReachedAnica($exception)
                ? new ReauthorizationRequiredException('The renewal of the credentials was interrupted, so it is unknown whether Anica replaced them. Authorize the account again.')
                : new ProviderException('Anica could not be reached.');
        }

        if ($response->successful()) {
            try {
                return $this->credentialsFrom($response, $current);
            } catch (ProviderException) {
                throw new ReauthorizationRequiredException('Anica answered the renewal in a way that could not be read, so it is unknown whether it replaced the credentials. Authorize the account again.');
            }
        }

        if (in_array($response->status(), [400, 401], true) && $response->json('error') === 'invalid_grant') {
            throw new ReauthorizationRequiredException('Anica rejected the refresh token. Authorize the account again.');
        }

        throw new ProviderException("Anica could not renew the credentials ({$this->errorCode($response)}).");
    }

    /**
     * Send a form-encoded request to an OAuth endpoint on the issuer.
     *
     * Requests are never retried: a repeated token request could consume a code or credential twice.
     *
     * @param  array<string, string>  $data
     *
     * @throws ProviderException When Anica cannot be reached.
     */
    private function postForm(string $path, array $data): Response
    {
        try {
            return $this->send($path, $data);
        } catch (ConnectionException) {
            throw new ProviderException('Anica could not be reached.');
        }
    }

    /**
     * Send a form-encoded request and let a connection failure through, for callers that must tell
     * whether the request could have reached Anica.
     *
     * @param  array<string, string>  $data
     *
     * @throws ConnectionException
     */
    private function send(string $path, array $data): Response
    {
        return Http::asForm()
            ->acceptJson()
            ->connectTimeout(self::CONNECT_TIMEOUT)
            ->timeout(self::TIMEOUT)
            ->post($this->settings->issuerEndpoint($path), $data);
    }

    /**
     * Determine whether a failed request may have reached Anica.
     *
     * Guzzle raises a ConnectException, or its ConnectTimeoutException, only when no connection to the
     * server was established, so nothing was delivered. Any other failure, such as a timeout while waiting
     * for the response, may have been processed by Anica, and so does a failure of unknown kind.
     */
    private function mayHaveReachedAnica(ConnectionException $exception): bool
    {
        return ! $exception->getPrevious() instanceof ConnectException;
    }

    /**
     * Read the token pair of a successful token response.
     *
     * The access token expires `expires_in` seconds after it was received, which is calculated here
     * from the moment of receipt because the response carries no absolute time. When a pair is being
     * renewed, its account-level metadata carries over.
     *
     * @throws ProviderException When the response is not a complete Bearer token pair.
     */
    private function credentialsFrom(Response $response, ?ProviderCredentials $renewing = null): ProviderCredentials
    {
        $body = $response->json();

        $accessToken = $this->nonBlankString($body['access_token'] ?? null);
        $refreshToken = $this->nonBlankString($body['refresh_token'] ?? null);
        $expiresIn = $body['expires_in'] ?? null;
        $tokenType = $body['token_type'] ?? null;

        if (! is_string($tokenType) || strcasecmp($tokenType, 'Bearer') !== 0
            || $accessToken === null || $refreshToken === null || ! is_int($expiresIn) || $expiresIn < 1) {
            throw new ProviderException('Anica returned an incomplete token response.');
        }

        return new ProviderCredentials($accessToken, $refreshToken, CarbonImmutable::now()->addSeconds($expiresIn), $this->scopesFrom($body['scope'] ?? null, $renewing === null ? self::SCOPES : ($renewing->scopes ?? [self::BACKUP_SCOPE])), $renewing->metadata ?? []);
    }

    /**
     * Read the granted scopes. A token response that omits `scope` grants exactly the scopes that were
     * requested (RFC 6749, section 5.1), so the scopes that were granted before are kept in that case, and a
     * new authorization is recorded with the ones it asked for.
     *
     * @param  list<string>  $fallback
     * @return list<string>
     */
    private function scopesFrom(mixed $scope, array $fallback): array
    {
        if (! is_string($scope) || trim($scope) === '') {
            return $fallback;
        }

        return array_values(array_filter(preg_split('/\s+/', trim($scope)) ?: []));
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
}
