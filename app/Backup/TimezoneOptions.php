<?php

namespace App\Backup;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

/**
 * Lists the timezones that can be chosen, ordered from the earliest offset to the latest, each labelled with how far
 * it is from GMT, for example "(GMT -12:00) Pacific/Midway".
 *
 * The offset is the one in force at the given moment, so a timezone that observes daylight saving time is labelled
 * with the offset it has right now. Timezones with the same offset stay in alphabetical order.
 */
final class TimezoneOptions
{
    /**
     * Get the labels of the timezones, by timezone identifier, from the earliest offset to the latest.
     *
     * @return array<string, string>
     */
    public function labels(?DateTimeInterface $at = null): array
    {
        $at = DateTimeImmutable::createFromInterface($at ?? new DateTimeImmutable);

        $offsets = [];

        foreach (DateTimeZone::listIdentifiers() as $identifier) {
            $offsets[$identifier] = (new DateTimeZone($identifier))->getOffset($at);
        }

        uksort($offsets, fn (string $a, string $b): int => [$offsets[$a], $a] <=> [$offsets[$b], $b]);

        $labels = [];

        foreach ($offsets as $identifier => $offset) {
            $labels[$identifier] = '(GMT '.$this->formatOffset($offset).') '.$identifier;
        }

        return $labels;
    }

    /**
     * Format an offset in seconds as a sign, hours and minutes, for example -03:30 or +00:00.
     */
    private function formatOffset(int $seconds): string
    {
        $minutes = intdiv(abs($seconds), 60);

        return sprintf('%s%02d:%02d', $seconds < 0 ? '-' : '+', intdiv($minutes, 60), $minutes % 60);
    }
}
