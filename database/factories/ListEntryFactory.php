<?php

namespace Database\Factories;

use App\Models\ListEntry;
use App\Models\ListVersion;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ListEntry>
 */
class ListEntryFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'list_version_id' => ListVersion::factory(),
            'provider_media_id' => (string) fake()->unique()->numberBetween(1, 99999999),
            'title' => fake()->words(3, true),
            'data' => [
                'episodes_total' => fake()->numberBetween(1, 26),
                'status' => fake()->randomElement(['planning', 'watching', 'on_hold', 'completed', 'dropped']),
                'score' => null,
                'episodes_watched' => 0,
                'started_at' => null,
                'completed_at' => null,
                'watched_episode_numbers' => [],
                'note' => null,
                'reminder' => null,
            ],
            'entry_hash' => hash('sha256', fake()->uuid()),
        ];
    }
}
