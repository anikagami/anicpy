<?php

use App\Backup\FieldValueFormatter;

test('formats values for display', function (mixed $value, string $expected) {
    expect((new FieldValueFormatter)->format($value))->toBe($expected);
})->with([
    'null' => [null, '—'],
    'true' => [true, 'Yes'],
    'false' => [false, 'No'],
    'integer' => [3, '3'],
    'string' => ['watching', 'watching'],
    'episode numbers' => [[13, 15, 16], '[13, 15, 16]'],
    'empty list' => [[], '[]'],
    'keyed data' => [['remind_at' => null, 'when_finished' => false], 'remind_at: —; when_finished: No'],
]);

test('names a field from the last part of its path', function (string $field, string $expected) {
    expect((new FieldValueFormatter)->label($field))->toBe($expected);
})->with([
    'plain field' => ['status', 'Status'],
    'snake case field' => ['episodes_watched', 'Episodes watched'],
    'provider field' => ['watched_episode_numbers', 'Watched episode numbers'],
]);
