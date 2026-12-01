<?php

namespace App\Enums;

enum DeviceAuthorizationState: string
{
    case Pending = 'pending';
    case Completed = 'completed';
    case Denied = 'denied';
    case Expired = 'expired';
    case Failed = 'failed';
}
