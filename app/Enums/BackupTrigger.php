<?php

namespace App\Enums;

enum BackupTrigger: string
{
    case Manual = 'manual';
    case Scheduled = 'scheduled';

    /**
     * Get the trigger as shown to the administrator.
     */
    public function label(): string
    {
        return match ($this) {
            self::Manual => __('Manual'),
            self::Scheduled => __('Scheduled'),
        };
    }
}
