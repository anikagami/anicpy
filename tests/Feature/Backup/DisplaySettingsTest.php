<?php

use App\Backup\DisplaySettings;
use App\Enums\ListView;
use App\Models\Setting;

test('shows the anime list in pages until told otherwise', function () {
    expect(app(DisplaySettings::class)->listView())->toBe(ListView::Paginated);
});

test('stores how the anime list is shown and reads it back', function () {
    $settings = app(DisplaySettings::class);

    $settings->saveListView(ListView::Full);

    expect($settings->listView())->toBe(ListView::Full)
        ->and((new DisplaySettings)->listView())->toBe(ListView::Full);
});

test('saving again replaces the choice instead of adding a row', function () {
    $settings = app(DisplaySettings::class);

    $settings->saveListView(ListView::Full);
    $settings->saveListView(ListView::Paginated);

    expect(Setting::query()->where('key', 'anime_list_view')->count())->toBe(1)
        ->and($settings->listView())->toBe(ListView::Paginated);
});

test('a stored value that is no longer valid reads as the default', function (mixed $value) {
    Setting::factory()->create(['key' => 'anime_list_view', 'value' => $value]);

    expect(app(DisplaySettings::class)->listView())->toBe(ListView::Paginated);
})->with([
    'a view that does not exist' => ['infinite'],
    'a value that is not text' => [5],
]);
