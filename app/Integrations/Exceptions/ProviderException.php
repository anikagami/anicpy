<?php

namespace App\Integrations\Exceptions;

use RuntimeException;

/**
 * A provider interaction failed.
 *
 * The message is stored in synchronization history and shown to the administrator, so it must
 * never contain credentials, response bodies or other sensitive data.
 */
class ProviderException extends RuntimeException {}
