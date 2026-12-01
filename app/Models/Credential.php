<?php

namespace App\Models;

use App\Integrations\Enums\AuthenticationType;
use Database\Factories\CredentialFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * The encrypted credentials one connection uses to reach its provider.
 *
 * The token field holds an OAuth access token or a personal access token. Only renewable
 * OAuth credentials have a refresh token.
 *
 * @property int $id
 * @property int $connection_id
 * @property AuthenticationType $authentication_type
 * @property string $token
 * @property string|null $refresh_token
 * @property Carbon|null $expires_at
 * @property array<int, string>|null $scopes
 * @property array<string, mixed>|null $metadata
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['connection_id', 'authentication_type', 'token', 'refresh_token', 'expires_at', 'scopes', 'metadata'])]
#[Hidden(['token', 'refresh_token', 'metadata'])]
class Credential extends Model
{
    /** @use HasFactory<CredentialFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'authentication_type' => AuthenticationType::class,
            'token' => 'encrypted',
            'refresh_token' => 'encrypted',
            'expires_at' => 'datetime',
            'scopes' => 'array',
            'metadata' => 'encrypted:array',
        ];
    }

    /**
     * Get the connection these credentials belong to.
     *
     * @return BelongsTo<Connection, $this>
     */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(Connection::class);
    }
}
