<?php

namespace Database\Factories;

use App\Enums\MediaType;
use App\Models\Connection;
use App\Models\ListVersion;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ListVersion>
 */
class ListVersionFactory extends Factory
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
            'media_type' => MediaType::Anime,
            'version_number' => 1,
            'content_hash' => hash('sha256', fake()->uuid()),
            'hash_format_version' => 2,
            'entry_count' => 0,
            'change_summary' => ['added' => 0, 'removed' => 0, 'updated' => 0],
        ];
    }
}
