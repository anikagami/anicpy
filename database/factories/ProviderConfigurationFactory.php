<?php

namespace Database\Factories;

use App\Models\ProviderConfiguration;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProviderConfiguration>
 */
class ProviderConfigurationFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'provider' => fake()->unique()->lexify('provider-????'),
            'client_id' => fake()->uuid(),
            'client_secret' => null,
            'callback_url' => null,
            'settings' => null,
        ];
    }

    /**
     * Indicate that the provider has a client secret and callback URL.
     */
    public function withClientSecret(): static
    {
        return $this->state(fn (array $attributes) => [
            'client_secret' => fake()->sha256(),
            'callback_url' => fake()->url(),
        ]);
    }

    /**
     * Indicate a public client, which has a client ID and no client secret.
     */
    public function withoutClientSecret(): static
    {
        return $this->state(fn (array $attributes) => [
            'client_secret' => null,
        ]);
    }

    /**
     * Indicate an OAuth app that the administrator set up with the provider: its client ID, its client secret and the
     * redirect address that was registered with it.
     */
    public function oauthApp(string $provider = 'mal'): static
    {
        return $this->state(fn (array $attributes) => [
            'provider' => $provider,
            'client_id' => 'client-id-1',
            'client_secret' => 'client-secret-1',
            'callback_url' => "https://anicpy.test/oauth/{$provider}/callback",
        ]);
    }
}
