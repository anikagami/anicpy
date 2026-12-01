<?php

use App\Backup\TimezoneOptions;
use Carbon\CarbonImmutable;

test('labels each timezone with its offset from GMT', function () {
    $labels = (new TimezoneOptions)->labels(CarbonImmutable::parse('2026-01-15 12:00:00', 'UTC'));

    expect($labels)
        ->toHaveKey('Pacific/Midway', '(GMT -11:00) Pacific/Midway')
        ->toHaveKey('America/St_Johns', '(GMT -03:30) America/St_Johns')
        ->toHaveKey('UTC', '(GMT +00:00) UTC')
        ->toHaveKey('Asia/Jakarta', '(GMT +07:00) Asia/Jakarta')
        ->toHaveKey('Asia/Kolkata', '(GMT +05:30) Asia/Kolkata')
        ->toHaveKey('Pacific/Kiritimati', '(GMT +14:00) Pacific/Kiritimati');
});

test('orders the timezones from the earliest offset to the latest and alphabetically within one offset', function () {
    $identifiers = array_keys((new TimezoneOptions)->labels(CarbonImmutable::parse('2026-01-15 12:00:00', 'UTC')));

    expect(array_slice($identifiers, 0, 4))->toBe(['Pacific/Midway', 'Pacific/Niue', 'Pacific/Pago_Pago', 'America/Adak'])
        ->and(array_slice($identifiers, -3))->toBe(['Pacific/Tongatapu', 'Pacific/Chatham', 'Pacific/Kiritimati'])
        ->and(array_search('America/Halifax', $identifiers))->toBeLessThan(array_search('America/St_Johns', $identifiers))
        ->and(array_search('UTC', $identifiers))->toBeLessThan(array_search('Asia/Jakarta', $identifiers));
});

test('labels a timezone with the offset it has at the given moment', function (string $at, string $label) {
    $labels = (new TimezoneOptions)->labels(CarbonImmutable::parse($at, 'UTC'));

    expect($labels['Europe/Paris'])->toBe($label);
})->with([
    'in winter' => ['2026-01-15 12:00:00', '(GMT +01:00) Europe/Paris'],
    'in summer' => ['2026-07-15 12:00:00', '(GMT +02:00) Europe/Paris'],
]);
