<?php

namespace Database\Factories;

use App\Integrations\Enums\AuthenticationType;
use App\Models\Connection;
use App\Models\Credential;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Credential>
 */
class CredentialFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'connection_id' => Connection::factory(),
            'authentication_type' => AuthenticationType::DeviceOAuth,
            'token' => fake()->sha256(),
            'refresh_token' => fake()->sha256(),
            'expires_at' => now()->addDays(7),
            'scopes' => ['account:read'],
            'metadata' => null,
        ];
    }

    /**
     * Indicate that the access token has already expired.
     */
    public function expired(): static
    {
        return $this->state(fn (array $attributes) => [
            'expires_at' => now()->subMinute(),
        ]);
    }

    /**
     * Indicate a personal access token, which has no refresh token, expiry or scopes.
     */
    public function personalAccessToken(): static
    {
        return $this->state(fn (array $attributes) => [
            'authentication_type' => AuthenticationType::PersonalAccessToken,
            'refresh_token' => null,
            'expires_at' => null,
            'scopes' => null,
        ]);
    }
}
