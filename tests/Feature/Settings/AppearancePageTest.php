<?php

use App\Backup\DisplaySettings;
use App\Enums\ListView;
use App\Models\Setting;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    $this->actingAs(User::factory()->create());
});

test('offers the anime list as pages or as the full list, starting on pages', function () {
    Livewire::test('pages::settings.appearance')
        ->assertSet('listView', 'paginated')
        ->assertSee('Anime list')
        ->assertSee('Pages of 25 entries')
        ->assertSee('The full list on one page')
        ->assertSee('A very long list takes longer to load.');
});

test('shows the choice that is stored', function () {
    app(DisplaySettings::class)->saveListView(ListView::Full);

    Livewire::test('pages::settings.appearance')->assertSet('listView', 'full');
});

test('saves the choice as soon as it is made', function (string $choice, ListView $expected) {
    app(DisplaySettings::class)->saveListView($expected === ListView::Full ? ListView::Paginated : ListView::Full);

    Livewire::test('pages::settings.appearance')
        ->set('listView', $choice)
        ->assertHasNoErrors()
        ->assertDispatched('toast-show');

    expect((new DisplaySettings)->listView())->toBe($expected);
})->with([
    'the full list' => ['full', ListView::Full],
    'pages' => ['paginated', ListView::Paginated],
]);

test('refuses a view that does not exist and stores nothing', function () {
    Livewire::test('pages::settings.appearance')
        ->set('listView', 'infinite')
        ->assertHasErrors('listView')
        ->assertNotDispatched('toast-show');

    expect(Setting::query()->where('key', 'anime_list_view')->exists())->toBeFalse();
});
