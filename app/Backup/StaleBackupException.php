<?php

namespace App\Backup;

use RuntimeException;

/**
 * A planned version can no longer be promoted because the connection's current version is not the one it was planned
 * against, for example because the same candidate was already promoted.
 *
 * The message is stored in synchronization history, so it is fixed text.
 */
class StaleBackupException extends RuntimeException {}
