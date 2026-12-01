<?php

namespace App\Enums;

/**
 * What a backup does with a verified, complete list.
 */
enum BackupDecision: string
{
    /** The connection has no version yet, so this list becomes version 1. */
    case Initial = 'initial';

    /** The list has the same personal content as the current version, so nothing is stored. */
    case Unchanged = 'unchanged';

    /** The list differs from the current version, so it becomes the next version. */
    case Changed = 'changed';
}
