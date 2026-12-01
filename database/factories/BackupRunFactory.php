<?php

namespace Database\Factories;

use App\Enums\BackupRunStatus;
use App\Enums\BackupTrigger;
use App\Enums\MediaType;
use App\Models\BackupRun;
use App\Models\Connection;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BackupRun>
 */
class BackupRunFactory extends Factory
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
            'trigger' => BackupTrigger::Manual,
            'status' => BackupRunStatus::Running,
            'started_at' => now(),
        ];
    }

    /**
     * Indicate that the run was started by the scheduler.
     */
    public function scheduled(): static
    {
        return $this->state(fn (array $attributes) => [
            'trigger' => BackupTrigger::Scheduled,
        ]);
    }

    /**
     * Indicate that the run finished successfully.
     */
    public function completed(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => BackupRunStatus::Completed,
            'finished_at' => $attributes['started_at']->copy()->addSeconds(3),
        ]);
    }

    /**
     * Indicate that the run failed with a sanitized error.
     */
    public function failed(string $error = 'The provider could not be reached.'): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => BackupRunStatus::Failed,
            'finished_at' => $attributes['started_at']->copy()->addSeconds(1),
            'error' => $error,
        ]);
    }
}
