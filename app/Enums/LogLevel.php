<?php

namespace App\Enums;

/**
 * How serious a log entry is. These are the eight levels of the application log, from the most to the least serious.
 */
enum LogLevel: string
{
    case Emergency = 'emergency';
    case Alert = 'alert';
    case Critical = 'critical';
    case Error = 'error';
    case Warning = 'warning';
    case Notice = 'notice';
    case Info = 'info';
    case Debug = 'debug';

    /**
     * Get the level as shown to the administrator.
     */
    public function label(): string
    {
        return match ($this) {
            self::Emergency => __('Emergency'),
            self::Alert => __('Alert'),
            self::Critical => __('Critical'),
            self::Error => __('Error'),
            self::Warning => __('Warning'),
            self::Notice => __('Notice'),
            self::Info => __('Info'),
            self::Debug => __('Debug'),
        };
    }

    /**
     * Get the badge color that shows the level.
     */
    public function color(): string
    {
        return match ($this) {
            self::Emergency, self::Alert, self::Critical, self::Error => 'red',
            self::Warning => 'amber',
            self::Notice => 'sky',
            self::Info => 'blue',
            self::Debug => 'zinc',
        };
    }
}
