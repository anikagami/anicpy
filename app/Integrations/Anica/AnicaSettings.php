<?php

namespace App\Integrations\Anica;

use App\Integrations\Exceptions\ProviderException;
use App\Models\ProviderConfiguration;
use Illuminate\Contracts\Config\Repository;

/**
 * Where Anica lives and which OAuth client talks to it.
 *
 * The OAuth client is a public client whose ID is pinned in code: it is identical for every account
 * and environment, and no client secret is ever sent. Only the two endpoint bases differ between
 * environments, and both come from configuration. They are read on every call so that a changed
 * setting applies even to long-lived instances.
 */
final readonly class AnicaSettings
{
    /**
     * The provider identifier stored on Anica connections and its shared configuration.
     */
    public const PROVIDER = 'anica';

    /**
     * Anica Backup's stable public OAuth client ID.
     */
    public const CLIENT_ID = '1e74e468-586c-4634-af6a-5aaf2d85c825';

    public function __construct(private Repository $config) {}

    /**
     * Get the base URL of the Anica server that hosts the OAuth and device pages, without a trailing slash.
     *
     * @throws ProviderException When the setting is missing or is not an HTTP(S) URL.
     */
    public function issuerUrl(): string
    {
        return $this->baseUrl('issuer_url', 'ANICA_ISSUER_URL');
    }

    /**
     * Get the full versioned base URL of the Anica REST API, without a trailing slash.
     *
     * @throws ProviderException When the setting is missing or is not an HTTP(S) URL.
     */
    public function apiUrl(): string
    {
        return $this->baseUrl('api_url', 'ANICA_API_URL');
    }

    /**
     * Build the URL of an OAuth endpoint on the issuer, such as "oauth2/token".
     *
     * @throws ProviderException When the issuer URL is not configured.
     */
    public function issuerEndpoint(string $path): string
    {
        return $this->issuerUrl().'/'.ltrim($path, '/');
    }

    /**
     * Build the URL of a REST endpoint under the versioned API base, such as "me/animelist".
     *
     * @throws ProviderException When the API URL is not configured.
     */
    public function apiEndpoint(string $path): string
    {
        return $this->apiUrl().'/'.ltrim($path, '/');
    }

    /**
     * Get the shared provider configuration, restoring it to the pinned public client if needed.
     *
     * The row is created by a migration so that it exists before the first pairing. Restoring it here
     * keeps the pinned client ID and the absence of a client secret and callback URL authoritative
     * even if the row was removed or edited.
     */
    public function providerConfiguration(): ProviderConfiguration
    {
        return ProviderConfiguration::query()->updateOrCreate(
            ['provider' => self::PROVIDER],
            ['client_id' => self::CLIENT_ID, 'client_secret' => null, 'callback_url' => null],
        );
    }

    /**
     * @throws ProviderException
     */
    private function baseUrl(string $key, string $environmentVariable): string
    {
        $value = $this->config->get("integrations.anica.{$key}");

        if (! is_string($value) || trim($value) === '') {
            throw new ProviderException("Anica is not configured: set {$environmentVariable}.");
        }

        $url = rtrim(trim($value), '/');

        if (! in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true) || filter_var($url, FILTER_VALIDATE_URL) === false) {
            throw new ProviderException("Anica is misconfigured: {$environmentVariable} must be an http(s) URL.");
        }

        return $url;
    }
}
