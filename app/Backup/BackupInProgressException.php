<?php

namespace App\Backup;

use RuntimeException;

/**
 * A backup of the connection is already running, so this one did not start.
 *
 * Nothing was recorded or changed. The message is fixed text.
 */
class BackupInProgressException extends RuntimeException {}
