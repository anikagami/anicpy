<?php

namespace App\Enums;

use App\Backup\SchedulerHeartbeat;

enum SchedulerStatus: string
{
    case Waiting = 'waiting';
    case Healthy = 'healthy';
    case Unhealthy = 'unhealthy';

    /**
     * Get the status as shown to the administrator.
     */
    public function label(): string
    {
        return match ($this) {
            self::Waiting => __('Waiting'),
            self::Healthy => __('Healthy'),
            self::Unhealthy => __('Unhealthy'),
        };
    }

    /**
     * Get the badge color that shows the status.
     */
    public function color(): string
    {
        return match ($this) {
            self::Waiting => 'zinc',
            self::Healthy => 'green',
            self::Unhealthy => 'red',
        };
    }

    /**
     * Get what the status means and what to do about it, as shown to the administrator.
     */
    public function description(): string
    {
        return match ($this) {
            self::Waiting => __('anicpy has not reported in yet. This is normal right after the container starts, and it should turn healthy within a minute or two.'),
            self::Healthy => __('anicpy reported in within the last :minutes minutes, so scheduled backups are being queued.', ['minutes' => SchedulerHeartbeat::RECENT_MINUTES]),
            self::Unhealthy => __('anicpy has not reported in for more than :minutes minutes, so no scheduled backups are being queued. The status updates every minute, so wait at least a couple of minutes first. If it does not change, try restarting the container.', ['minutes' => SchedulerHeartbeat::RECENT_MINUTES]),
        };
    }
}
