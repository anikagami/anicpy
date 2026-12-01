<?php

use App\Models\ListEntry;
use App\Models\ListVersion;
use Illuminate\Database\UniqueConstraintViolationException;

test('a provider anime appears once per version but may recur in other versions', function () {
    $version = ListVersion::factory()->create();
    ListEntry::factory()->for($version, 'version')->create(['provider_media_id' => '1535']);

    ListEntry::factory()->create(['provider_media_id' => '1535']);

    expect(fn () => ListEntry::factory()->for($version, 'version')->create(['provider_media_id' => '1535']))
        ->toThrow(UniqueConstraintViolationException::class);
});

test('the provider\'s own record is read back as it was stored', function () {
    $data = [
        'score' => 8,
        'is_rewatching' => false,
        'tags' => ['favorite', 'comfort'],
        'note' => ['body' => 'Rewatch with friends', 'updated_at' => null],
        'start_date' => '2026-01',
    ];

    $entry = ListEntry::factory()->create(['provider_media_id' => '1535', 'data' => $data])->fresh();

    expect($entry->provider_media_id)->toBe('1535')
        ->and($entry->data)->toBe($data)
        ->and($entry->field('is_rewatching'))->toBeFalse()
        ->and($entry->field('tags'))->toBe(['favorite', 'comfort'])
        ->and($entry->field('note.body'))->toBe('Rewatch with friends');
});

test('a field the record does not hold reads as null rather than as a default', function () {
    $entry = ListEntry::factory()->create(['data' => ['status' => 'watching']])->fresh();

    expect($entry->field('status'))->toBe('watching')
        ->and($entry->field('score'))->toBeNull()
        ->and($entry->field('note.body'))->toBeNull()
        ->and($entry->field('episodes_watched'))->toBeNull();
});

test('entries are removed with their version', function () {
    $version = ListVersion::factory()->create();
    ListEntry::factory()->count(3)->for($version, 'version')->create();

    expect($version->entries)->toHaveCount(3);

    $version->delete();

    expect(ListEntry::query()->count())->toBe(0);
});
