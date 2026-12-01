<?php

use App\Integrations\Data\MediaEntry;
use App\Integrations\Data\MediaList;
use App\Integrations\Data\ProviderCapabilities;
use App\Integrations\Data\ProviderCredentials;
use App\Integrations\Enums\ListField;
use Carbon\CarbonImmutable;

afterEach(fn () => CarbonImmutable::setTestNow());

test('a list keeps its entries in the order they were supplied', function () {
    $list = new MediaList([
        new MediaEntry('20', 'Second'),
        new MediaEntry('3', 'First'),
    ]);

    expect($list)->toHaveCount(2)
        ->and(array_map(fn (MediaEntry $entry) => $entry->providerMediaId, $list->entries))->toBe(['20', '3']);
});

test('an empty list is a valid complete list', function () {
    expect(new MediaList)->toHaveCount(0);
});

test('a list rejects the same provider ID twice', function () {
    expect(fn () => new MediaList([new MediaEntry('7', 'One'), new MediaEntry('7', 'Again')]))
        ->toThrow(InvalidArgumentException::class, 'provider ID [7] more than once');
});

test('an entry requires a provider ID and starts with no fields of the provider\'s own', function () {
    $entry = new MediaEntry('1535', 'Death Note');

    expect($entry->title)->toBe('Death Note')
        ->and($entry->fields)->toBe([])
        ->and(fn () => new MediaEntry('', 'Nameless'))->toThrow(InvalidArgumentException::class);
});

test('credentials without a known expiry never expire', function () {
    expect((new ProviderCredentials('pat'))->expiresWithin(86400))->toBeFalse();
});

test('credentials report expiry within a leeway', function () {
    CarbonImmutable::setTestNow('2026-11-27 12:00:00');

    $expiresInTenMinutes = new ProviderCredentials('token', expiresAt: CarbonImmutable::now()->addMinutes(10));

    expect($expiresInTenMinutes->expiresWithin(0))->toBeFalse()
        ->and($expiresInTenMinutes->expiresWithin(300))->toBeFalse()
        ->and($expiresInTenMinutes->expiresWithin(600))->toBeTrue()
        ->and((new ProviderCredentials('token', expiresAt: CarbonImmutable::now()->subSecond()))->expiresWithin(0))->toBeTrue();
});

test('credential secrets stay out of dumps', function () {
    $credentials = new ProviderCredentials(
        token: 'access-secret',
        refreshToken: 'refresh-secret',
        metadata: ['account' => 'metadata-secret'],
    );

    ob_start();
    var_dump($credentials);
    $dump = ob_get_clean();

    expect($dump)->not->toContain('access-secret')
        ->and($dump)->not->toContain('refresh-secret')
        ->and($dump)->not->toContain('metadata-secret');
});

test('capabilities report which list fields a provider supplies', function () {
    $capabilities = new ProviderCapabilities([ListField::Status, ListField::Notes]);

    expect($capabilities->supportsListField(ListField::Notes))->toBeTrue()
        ->and($capabilities->supportsListField(ListField::Score))->toBeFalse();
});
