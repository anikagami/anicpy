<?php

namespace App\Models;

use Database\Factories\ProviderConfigurationFactory;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Settings shared by every account of one provider, such as an OAuth application.
 *
 * A provider that needs no shared setup (for example a personal access token provider)
 * has no row here.
 *
 * @property int $id
 * @property string $provider
 * @property string|null $client_id
 * @property string|null $client_secret
 * @property string|null $callback_url
 * @property array<string, mixed>|null $settings
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['provider', 'client_id', 'client_secret', 'callback_url', 'settings'])]
#[Hidden(['client_secret'])]
class ProviderConfiguration extends Model
{
    /** @use HasFactory<ProviderConfigurationFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'client_secret' => 'encrypted',
            'settings' => 'array',
        ];
    }

    /**
     * Determine whether a client secret is stored at all, readable or not.
     *
     * It is what tells a confidential client, which has a secret, from a public one, which has none.
     */
    public function hasStoredClientSecret(): bool
    {
        return filled($this->getAttributes()['client_secret'] ?? null);
    }

    /**
     * Determine whether a client secret is stored that can still be read.
     *
     * A secret encrypted with another application key cannot be decrypted. It counts as missing, so that the
     * administrator is asked for it again instead of a request failing on it.
     */
    public function hasClientSecret(): bool
    {
        try {
            return filled($this->client_secret);
        } catch (DecryptException) {
            return false;
        }
    }

    /**
     * Determine whether an OAuth client is set up: its ID and the callback address that was registered with the
     * provider are present, and so is its secret when it has one.
     *
     * The secret is optional, because a public client has none. A secret that is stored but can no longer be read is
     * what is missing, though, since the client would then be used as a public one by mistake.
     */
    public function isClientConfigured(): bool
    {
        return filled($this->client_id)
            && filled($this->callback_url)
            && (! $this->hasStoredClientSecret() || $this->hasClientSecret());
    }

    /**
     * Get the connections that use this shared configuration.
     *
     * @return HasMany<Connection, $this>
     */
    public function connections(): HasMany
    {
        return $this->hasMany(Connection::class, 'provider', 'provider');
    }

    /**
     * Get the device pairing requests made with this configuration.
     *
     * @return HasMany<DeviceAuthorization, $this>
     */
    public function deviceAuthorizations(): HasMany
    {
        return $this->hasMany(DeviceAuthorization::class);
    }
}
