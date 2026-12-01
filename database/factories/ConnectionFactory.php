<?php

namespace Database\Factories;

use App\Enums\BackupSchedule;
use App\Enums\ConnectionStatus;
use App\Models\Connection;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Connection>
 */
class ConnectionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'provider' => 'anica',
            'provider_user_id' => (string) fake()->unique()->numberBetween(1000, 99999999),
            'username' => fake()->unique()->userName(),
            'display_name' => null,
            'status' => ConnectionStatus::Connected,
            'schedule' => BackupSchedule::Weekly,
            'schedule_time' => '03:00',
        ];
    }

    /**
     * Configure the factory.
     *
     * A connection that is created as already synced, or changed, has its anime list synced or changed at that time too,
     * since that is the list every connection starts with and the one its backups are counted against.
     */
    public function configure(): static
    {
        return $this->afterCreating(function (Connection $connection): void {
            if ($connection->last_synced_at !== null || $connection->last_changed_at !== null) {
                $connection->ensureList()->update([
                    'last_synced_at' => $connection->last_synced_at,
                    'last_changed_at' => $connection->last_changed_at,
                ]);
            }
        });
    }

    /**
     * Indicate that the account must be authorized again before it can be backed up.
     */
    public function reauthorizationRequired(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => ConnectionStatus::ReauthorizationRequired,
        ]);
    }

    /**
     * Indicate that the account was disconnected from its provider.
     */
    public function disconnected(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => ConnectionStatus::Disconnected,
        ]);
    }
}
