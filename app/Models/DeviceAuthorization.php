<?php

namespace App\Models;

use App\Enums\DeviceAuthorizationState;
use Database\Factories\DeviceAuthorizationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A pending device pairing request that the administrator approves in the provider's browser page.
 *
 * A reconnect request records the existing connection it may attach credentials to.
 *
 * @property int $id
 * @property int $provider_configuration_id
 * @property int|null $connection_id
 * @property string $device_code
 * @property string $user_code
 * @property string $verification_uri
 * @property string|null $verification_uri_complete
 * @property Carbon $expires_at
 * @property int $polling_interval
 * @property Carbon|null $next_poll_at
 * @property DeviceAuthorizationState $state
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'provider_configuration_id',
    'connection_id',
    'device_code',
    'user_code',
    'verification_uri',
    'verification_uri_complete',
    'expires_at',
    'polling_interval',
    'next_poll_at',
    'state',
])]
#[Hidden(['device_code'])]
class DeviceAuthorization extends Model
{
    /** @use HasFactory<DeviceAuthorizationFactory> */
    use HasFactory;

    /**
     * The model's default attribute values.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'polling_interval' => 5,
        'state' => 'pending',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'device_code' => 'encrypted',
            'expires_at' => 'datetime',
            'polling_interval' => 'integer',
            'next_poll_at' => 'datetime',
            'state' => DeviceAuthorizationState::class,
        ];
    }

    /**
     * Get the user code as it is shown, with a hyphen in the middle: ABCD1234 as ABCD-1234.
     *
     * Providers accept the code with or without the hyphen, but the page that asks for it shows a hyphenated
     * placeholder, so showing the same shape is less confusing. Only the display changes, never the stored code.
     * A code that is not eight letters and digits is shown as it was received.
     */
    public function displayUserCode(): string
    {
        $characters = preg_replace('/[^A-Za-z0-9]/', '', $this->user_code);

        return strlen($characters) === 8
            ? substr($characters, 0, 4).'-'.substr($characters, 4)
            : $this->user_code;
    }

    /**
     * Get the provider configuration the request was made with.
     *
     * @return BelongsTo<ProviderConfiguration, $this>
     */
    public function providerConfiguration(): BelongsTo
    {
        return $this->belongsTo(ProviderConfiguration::class);
    }

    /**
     * Get the existing connection being reconnected, if this is not a new pairing.
     *
     * @return BelongsTo<Connection, $this>
     */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(Connection::class);
    }
}
