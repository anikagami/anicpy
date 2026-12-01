<?php

namespace App\Backup;

use Illuminate\Support\Str;

/**
 * Turns stored field values and field names into text for the administrator.
 *
 * Lists are written in brackets, so a list of watched episode numbers reads as [13, 15, 16] and an empty one as [].
 * The same text is used wherever a field is shown, so a value looks the same in an entry and in a comparison.
 */
final class FieldValueFormatter
{
    /**
     * Get the text for a value.
     */
    public function format(mixed $value): string
    {
        return match (true) {
            $value === null => '—',
            is_bool($value) => $value ? __('Yes') : __('No'),
            is_array($value) && array_is_list($value) => '['.implode(', ', array_map($this->format(...), $value)).']',
            is_array($value) => collect($value)
                ->map(fn (mixed $item, int|string $key): string => $key.': '.$this->format($item))
                ->implode('; '),
            default => (string) $value,
        };
    }

    /**
     * Get the name to show for a field, such as "Watched episode numbers" for "watched_episode_numbers".
     */
    public function label(string $field): string
    {
        return Str::of(Str::afterLast($field, '.'))->replace('_', ' ')->trim()->ucfirst()->toString();
    }
}
