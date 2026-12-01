<?php

namespace App\Enums;

enum BackupRunStatus: string
{
    case Running = 'running';
    case Completed = 'completed';
    case Failed = 'failed';

    /**
     * Get the status as shown to the administrator.
     */
    public function label(): string
    {
        return match ($this) {
            self::Running => __('Running'),
            self::Completed => __('Completed'),
            self::Failed => __('Failed'),
        };
    }

    /**
     * Get the badge color that shows the status.
     */
    public function color(): string
    {
        return match ($this) {
            self::Running => 'blue',
            self::Completed => 'green',
            self::Failed => 'red',
        };
    }
}
