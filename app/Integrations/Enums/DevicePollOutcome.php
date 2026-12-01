<?php

namespace App\Integrations\Enums;

/**
 * The result of one device authorization poll.
 */
enum DevicePollOutcome
{
    /** The administrator has not decided yet; poll again after the current interval. */
    case Pending;

    /** The provider asked for slower polling; lengthen the interval before polling again. */
    case SlowDown;

    /** The administrator denied the request; stop polling. */
    case Denied;

    /** The pairing session ended without approval; request a fresh device code to pair again. */
    case Expired;

    /** The administrator approved the request and credentials were issued. */
    case Approved;
}
