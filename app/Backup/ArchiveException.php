<?php

namespace App\Backup;

use RuntimeException;

/**
 * An archive file could not be built, written or verified.
 *
 * The message is stored in synchronization history and shown to the administrator, so it is fixed text that never
 * contains paths, file contents or credentials.
 */
class ArchiveException extends RuntimeException {}
