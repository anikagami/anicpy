<?php

/**
 * Read the proxies setting that the trustedproxy config file makes of the given TRUSTED_PROXIES value, where null means it is not set.
 *
 * @return string|array<int, string>
 */
function trustedProxiesSettingFor(?string $value): string|array
{
    $previous = ['env' => $_ENV['TRUSTED_PROXIES'] ?? null, 'server' => $_SERVER['TRUSTED_PROXIES'] ?? null, 'process' => getenv('TRUSTED_PROXIES')];

    if ($value === null) {
        unset($_ENV['TRUSTED_PROXIES'], $_SERVER['TRUSTED_PROXIES']);
        putenv('TRUSTED_PROXIES');
    } else {
        $_ENV['TRUSTED_PROXIES'] = $_SERVER['TRUSTED_PROXIES'] = $value;
        putenv("TRUSTED_PROXIES={$value}");
    }

    try {
        return (require config_path('trustedproxy.php'))['proxies'];
    } finally {
        foreach (['env' => &$_ENV, 'server' => &$_SERVER] as $name => &$variables) {
            if ($previous[$name] === null) {
                unset($variables['TRUSTED_PROXIES']);
            } else {
                $variables['TRUSTED_PROXIES'] = $previous[$name];
            }
        }

        putenv($previous['process'] === false ? 'TRUSTED_PROXIES' : "TRUSTED_PROXIES={$previous['process']}");
    }
}

test('builds links from the scheme and host a proxy forwarded, whatever the proxy\'s address', function (string $proxyAddress) {
    $response = $this
        ->withServerVariables(['REMOTE_ADDR' => $proxyAddress])
        ->withHeaders([
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Host' => 'backup.example.test',
            'X-Forwarded-Port' => '443',
        ])
        ->get(route('dashboard', absolute: false));

    $response->assertRedirect('https://backup.example.test/login');
})->with([
    'the loopback address' => '127.0.0.1',
    'a Docker network address' => '172.18.0.2',
    'a public address' => '203.0.113.7',
]);

test('believes the forwarded headers of a sender the trusted proxies setting names', function (string $trusted, string $senderAddress) {
    config(['trustedproxy.proxies' => $trusted]);

    $response = $this
        ->withServerVariables(['REMOTE_ADDR' => $senderAddress])
        ->withHeaders([
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Host' => 'backup.example.test',
            'X-Forwarded-Port' => '443',
        ])
        ->get(route('dashboard', absolute: false));

    $response->assertRedirect('https://backup.example.test/login');
})->with([
    'a sender inside a listed network' => ['172.18.0.0/16,10.0.0.5', '172.18.0.2'],
    'a sender listed by its address, after a space' => ['172.18.0.0/16, 10.0.0.5', '10.0.0.5'],
]);

test('ignores the forwarded headers of a sender the trusted proxies setting does not name', function (string|array $trusted, string $senderAddress) {
    config(['trustedproxy.proxies' => $trusted]);

    $response = $this
        ->withServerVariables(['REMOTE_ADDR' => $senderAddress])
        ->withHeaders([
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Host' => 'backup.example.test',
            'X-Forwarded-Port' => '443',
        ])
        ->get(route('dashboard', absolute: false));

    $response->assertRedirectContains('/login');
    expect($response->headers->get('Location'))->not->toContain('backup.example.test');
})->with([
    'a sender outside the list' => ['172.18.0.0/16,10.0.0.5', '203.0.113.7'],
    'a sender when no proxy is trusted' => [[], '172.18.0.2'],
]);

test('reads TRUSTED_PROXIES as every sender when blank, no proxy for none and the list given otherwise', function (?string $value, string|array $expected) {
    expect(trustedProxiesSettingFor($value))->toBe($expected);
})->with([
    'not set' => [null, '*'],
    'left empty, as an unset variable of a compose file' => ['', '*'],
    'only spaces' => ['  ', '*'],
    'a star' => ['*', '*'],
    'none' => ['none', []],
    'none in capitals, between spaces' => [' NONE ', []],
    'a list of an address and a network' => ['172.18.0.0/16, 10.0.0.5', '172.18.0.0/16, 10.0.0.5'],
]);
