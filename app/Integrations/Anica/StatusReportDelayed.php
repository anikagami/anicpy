<?php

namespace App\Integrations\Anica;

use RuntimeException;

/**
 * A status report did not reach Anica for a reason that may pass, so it can be tried again.
 */
final class StatusReportDelayed extends RuntimeException
{
    /**
     * @param  int|null  $retryAfter  How many seconds Anica asked to wait, or null when it did not say.
     */
    public function __construct(public readonly ?int $retryAfter = null)
    {
        parent::__construct('The backup status could not be reported to Anica right now.');
    }
}
