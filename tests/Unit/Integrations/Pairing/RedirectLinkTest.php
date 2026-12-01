<?php

use App\Integrations\Pairing\RedirectLink;

test('reads the state and the code from an address on any host', function (string $text) {
    $link = RedirectLink::fromText($text);

    expect($link->state)->toBe('state-1')
        ->and($link->code)->toBe('code 1+/=')
        ->and($link->error)->toBeNull();
})->with([
    'the registered callback' => ['https://anicpy.test/oauth/mal/callback?code=code%201%2B%2F%3D&state=state-1'],
    'an address that never loaded' => ['http://localhost:9/?state=state-1&code=code%201%2B%2F%3D'],
    'an address without a scheme' => ['localhost:8000/oauth/mal/callback?code=code%201%2B%2F%3D&state=state-1'],
    'surrounding whitespace and a fragment' => ["  https://anicpy.test/cb?state=state-1&code=code%201%2B%2F%3D#_=_ \n"],
]);

test('reads a refusal that carries an error instead of a code', function () {
    $link = RedirectLink::fromText('https://anicpy.test/oauth/mal/callback?error=access_denied&state=state-1');

    expect($link->state)->toBe('state-1')
        ->and($link->code)->toBeNull()
        ->and($link->error)->toBe('access_denied');
});

test('does not take anything else for the address of a return', function (string $text) {
    expect(RedirectLink::fromText($text))->toBeNull();
})->with([
    'nothing' => [''],
    'text without a query' => ['https://anicpy.test/oauth/mal/callback'],
    'the authorization page of the provider, which has a state but no code' => ['https://myanimelist.net/v1/oauth2/authorize?response_type=code&state=state-1&client_id=1'],
    'a code without a state' => ['https://anicpy.test/cb?code=code-1'],
    'a blank state' => ['https://anicpy.test/cb?state=%20&code=code-1'],
    'a blank code' => ['https://anicpy.test/cb?state=state-1&code='],
    'values repeated as lists' => ['https://anicpy.test/cb?state[]=a&code[]=b&error[]=c'],
]);
