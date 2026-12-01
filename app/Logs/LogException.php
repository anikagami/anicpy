<?php

namespace App\Logs;

use RuntimeException;

/**
 * A log file could not be deleted or emptied.
 *
 * The message is shown to the administrator, so it is fixed text that never contains paths or file contents.
 */
class LogException extends RuntimeException {}
