<?php

use App\Integrations\Anica\AnicaSettings;
use App\Integrations\Exceptions\ProviderException;
use App\Models\ProviderConfiguration;

test('the Anica provider configuration exists after migrating, as a public client with the pinned ID', function () {
    $configuration = ProviderConfiguration::query()->where('provider', 'anica')->sole();

    expect($configuration->client_id)->toBe('1e74e468-586c-4634-af6a-5aaf2d85c825')
        ->and($configuration->client_secret)->toBeNull()
        ->and($configuration->callback_url)->toBeNull();
});

test('endpoints are built from the configured issuer and API bases', function () {
    config()->set('integrations.anica', [
        'issuer_url' => 'https://issuer.example.test/',
        'api_url' => 'https://api.example.test/v2/',
    ]);

    $settings = app(AnicaSettings::class);

    expect($settings->issuerUrl())->toBe('https://issuer.example.test')
        ->and($settings->issuerEndpoint('oauth2/token'))->toBe('https://issuer.example.test/oauth2/token')
        ->and($settings->issuerEndpoint('/oauth2/device/code'))->toBe('https://issuer.example.test/oauth2/device/code')
        ->and($settings->apiUrl())->toBe('https://api.example.test/v2')
        ->and($settings->apiEndpoint('me/animelist'))->toBe('https://api.example.test/v2/me/animelist');
});

test('a changed setting applies to an instance that already exists', function () {
    config()->set('integrations.anica', ['issuer_url' => 'https://one.test', 'api_url' => 'https://api.one.test/v1']);
    $settings = app(AnicaSettings::class);

    config()->set('integrations.anica', ['issuer_url' => 'https://two.test', 'api_url' => 'https://api.two.test/v1']);

    expect($settings->issuerEndpoint('oauth2/token'))->toBe('https://two.test/oauth2/token')
        ->and($settings->apiEndpoint('me'))->toBe('https://api.two.test/v1/me');
});

test('the endpoint bases are read from the environment settings the example file documents', function () {
    expect(config('integrations.anica.issuer_url'))->toBe('https://issuer.default.test')
        ->and(config('integrations.anica.api_url'))->toBe('https://api.default.test/v1');
});

test('the endpoint bases fall back to the production Anica when the environment leaves them unset or blank', function (?string $value) {
    $names = ['ANICA_ISSUER_URL', 'ANICA_API_URL'];
    $original = [];

    foreach ($names as $name) {
        $original[$name] = [$_ENV[$name] ?? null, $_SERVER[$name] ?? null, getenv($name)];

        if ($value === null) {
            unset($_ENV[$name], $_SERVER[$name]);
            putenv($name);
        } else {
            $_ENV[$name] = $_SERVER[$name] = $value;
            putenv("{$name}={$value}");
        }
    }

    try {
        $configuration = require config_path('integrations.php');
    } finally {
        foreach ($original as $name => [$env, $server, $process]) {
            if ($env === null) {
                unset($_ENV[$name]);
            } else {
                $_ENV[$name] = $env;
            }

            if ($server === null) {
                unset($_SERVER[$name]);
            } else {
                $_SERVER[$name] = $server;
            }

            putenv($process === false ? $name : "{$name}={$process}");
        }
    }

    expect($configuration['anica'])->toBe([
        'issuer_url' => 'https://anica.jp',
        'api_url' => 'https://api.anica.jp/v1',
    ]);
})->with([
    'unset' => [null],
    'blank' => [''],
]);

test('rejects an issuer URL that is missing or not an HTTP URL', function (?string $value) {
    config()->set('integrations.anica', ['issuer_url' => $value, 'api_url' => 'https://api.default.test/v1']);

    expect(fn () => app(AnicaSettings::class)->issuerUrl())
        ->toThrow(ProviderException::class, 'ANICA_ISSUER_URL');
})->with([
    'unset' => [null],
    'blank' => ['  '],
    'not a URL' => ['issuer.default.test'],
    'not http' => ['ftp://issuer.default.test'],
]);

test('rejects an API URL that is missing or not an HTTP URL', function (?string $value) {
    config()->set('integrations.anica', ['issuer_url' => 'https://issuer.default.test', 'api_url' => $value]);

    expect(fn () => app(AnicaSettings::class)->apiEndpoint('me'))
        ->toThrow(ProviderException::class, 'ANICA_API_URL');
})->with([
    'unset' => [null],
    'blank' => [''],
    'not a URL' => ['api.default.test/v1'],
    'not http' => ['file:///etc/passwd'],
]);

test('restores the pinned client when the provider configuration was edited', function () {
    ProviderConfiguration::query()->where('provider', 'anica')->update([
        'client_id' => 'another-client',
        'callback_url' => 'https://example.test/callback',
    ]);
    ProviderConfiguration::query()->where('provider', 'anica')->sole()->update(['client_secret' => 'a-secret']);

    $configuration = app(AnicaSettings::class)->providerConfiguration();

    expect($configuration->client_id)->toBe('1e74e468-586c-4634-af6a-5aaf2d85c825')
        ->and($configuration->client_secret)->toBeNull()
        ->and($configuration->callback_url)->toBeNull()
        ->and(ProviderConfiguration::query()->where('provider', 'anica')->count())->toBe(1);
});

test('recreates the provider configuration when it was removed', function () {
    ProviderConfiguration::query()->where('provider', 'anica')->delete();

    $configuration = app(AnicaSettings::class)->providerConfiguration();

    expect($configuration->exists)->toBeTrue()
        ->and($configuration->client_id)->toBe('1e74e468-586c-4634-af6a-5aaf2d85c825');
    $this->assertModelExists($configuration);
});
