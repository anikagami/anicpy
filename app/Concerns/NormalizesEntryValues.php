<?php

namespace App\Concerns;

/**
 * The value rules that every provider's entry format shares, so that an unknown value, a missing one and an empty one
 * all read the same.
 */
trait NormalizesEntryValues
{
    /**
     * Get a text, where an empty text is no text at all.
     */
    protected function text(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : (string) $value;
    }

    /**
     * Get a whole number, or null when there is none.
     */
    protected function nullableInt(mixed $value): ?int
    {
        return $value === null ? null : (int) $value;
    }

    /**
     * Get a flag, or null when the provider did not say.
     */
    protected function nullableBool(mixed $value): ?bool
    {
        return $value === null ? null : (bool) $value;
    }
}
