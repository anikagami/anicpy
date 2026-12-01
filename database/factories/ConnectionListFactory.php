<?php

namespace Database\Factories;

use App\Enums\MediaType;
use App\Models\Connection;
use App\Models\ConnectionList;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ConnectionList>
 */
class ConnectionListFactory extends Factory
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
            'media_type' => MediaType::Manga,
            'enabled' => true,
        ];
    }

    /**
     * Indicate that the list is the given kind.
     */
    public function of(MediaType $type): static
    {
        return $this->state(fn (array $attributes) => ['media_type' => $type]);
    }

    /**
     * Indicate that the list is not backed up.
     */
    public function disabled(): static
    {
        return $this->state(fn (array $attributes) => ['enabled' => false]);
    }
}
