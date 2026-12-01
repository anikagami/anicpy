<?php

namespace Database\Factories;

use App\Enums\DeviceAuthorizationState;
use App\Models\DeviceAuthorization;
use App\Models\ProviderConfiguration;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DeviceAuthorization>
 */
class DeviceAuthorizationFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'provider_configuration_id' => ProviderConfiguration::factory(),
            'connection_id' => null,
            'device_code' => fake()->sha256(),
            'user_code' => strtoupper(fake()->bothify('????-####')),
            'verification_uri' => 'https://issuer.default.test/oauth2/device',
            'verification_uri_complete' => null,
            'expires_at' => now()->addSeconds(600),
            'polling_interval' => 5,
            'next_poll_at' => null,
            'state' => DeviceAuthorizationState::Pending,
        ];
    }

    /**
     * Indicate that the pairing window has passed.
     */
    public function expired(): static
    {
        return $this->state(fn (array $attributes) => [
            'expires_at' => now()->subMinute(),
            'state' => DeviceAuthorizationState::Expired,
        ]);
    }

    /**
     * Indicate that the administrator denied the request.
     */
    public function denied(): static
    {
        return $this->state(fn (array $attributes) => [
            'state' => DeviceAuthorizationState::Denied,
        ]);
    }

    /**
     * Indicate that the request was approved and consumed.
     */
    public function completed(): static
    {
        return $this->state(fn (array $attributes) => [
            'state' => DeviceAuthorizationState::Completed,
        ]);
    }
}
