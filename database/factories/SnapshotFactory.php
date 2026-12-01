<?php

namespace Database\Factories;

use App\Enums\MediaType;
use App\Models\Connection;
use App\Models\Snapshot;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Snapshot>
 */
class SnapshotFactory extends Factory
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
            'path' => 'anica/'.fake()->uuid().'/2026/11/20261127T030000Z-v0001.json.gz',
            'content_hash' => hash('sha256', fake()->uuid()),
            'hash_format_version' => 2,
            'file_checksum' => hash('sha256', fake()->uuid()),
            'size_bytes' => fake()->numberBetween(200, 500000),
            'entry_count' => 0,
            'change_summary' => ['added' => 0, 'removed' => 0, 'updated' => 0],
        ];
    }
}
