<?php

use App\Models\User;

test('every page uses the logo as its favicon', function (bool $signedIn) {
    if ($signedIn) {
        $this->actingAs(User::factory()->create());
    }

    $this->get(route($signedIn ? 'dashboard' : 'login'))
        ->assertOk()
        ->assertSee('<link rel="icon" href="/favicon.ico" sizes="48x48">', false)
        ->assertSee('<link rel="icon" href="/logo.png" type="image/png" sizes="256x256">', false)
        ->assertSee('<link rel="apple-touch-icon" href="/apple-touch-icon.png">', false)
        ->assertDontSee('favicon.svg', false);
})->with([
    'a signed-in page' => [true],
    'a signed-out page' => [false],
]);

test('the icons the pages link to exist and are made from the logo', function () {
    $ico = file_get_contents(public_path('favicon.ico'));
    $touch = getimagesize(public_path('apple-touch-icon.png'));
    $logo = getimagesize(public_path('logo.png'));

    expect(unpack('vreserved/vtype/vcount', $ico))->toBe(['reserved' => 0, 'type' => 1, 'count' => 3])
        ->and($touch[0].'x'.$touch[1])->toBe('180x180')
        ->and($touch['mime'])->toBe('image/png')
        ->and($logo[0].'x'.$logo[1])->toBe('256x256')
        ->and(public_path('favicon.svg'))->not->toBeFile();
});
