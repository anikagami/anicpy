<?php

namespace App\Enums;

enum ConnectionStatus: string
{
    case Connected = 'connected';
    case ReauthorizationRequired = 'reauthorization_required';
    case Disconnected = 'disconnected';

    /**
     * Get the status as shown to the administrator.
     */
    public function label(): string
    {
        return match ($this) {
            self::Connected => __('Connected'),
            self::ReauthorizationRequired => __('Reauthorization required'),
            self::Disconnected => __('Disconnected'),
        };
    }

    /**
     * Get the badge color that shows the status.
     */
    public function color(): string
    {
        return match ($this) {
            self::Connected => 'green',
            self::ReauthorizationRequired => 'amber',
            self::Disconnected => 'zinc',
        };
    }
}
