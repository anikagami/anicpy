<?php

use App\Integrations\Contracts\AuthorizationCodeProvider;
use App\Integrations\Contracts\DeviceOAuthProvider;
use App\Integrations\Contracts\MediaProvider;
use App\Integrations\Contracts\PersonalAccessTokenProvider;
use App\Integrations\Contracts\RenewsCredentials;
use App\Integrations\Data\MediaEntry;
use App\Integrations\Data\MediaList;
use App\Integrations\Data\ProviderCapabilities;
use App\Integrations\Data\ProviderCredentials;
use App\Integrations\Data\RemoteAccount;
use App\Integrations\Enums\AuthenticationFeature;
use App\Integrations\Enums\AuthenticationType;
use App\Integrations\Enums\ListField;
use App\Integrations\Exceptions\ProviderException;
use App\Integrations\Exceptions\ReauthorizationRequiredException;
use App\Integrations\Exceptions\UnknownProviderException;
use App\Integrations\ProviderRegistry;
use Carbon\CarbonImmutable;
use Tests\Support\FakeAnimeProvider;
use Tests\Support\FakeAuthenticationProvider;
use Tests\Support\FakeDeviceOAuthAuthentication;
use Tests\Support\FakePersonalAccessTokenAuthentication;
use Tests\Support\FakeRenewableDeviceOAuthAuthentication;

beforeEach(function () {
    $this->registry = new ProviderRegistry(app());
});

test('retrieval and authentication are resolved by identifier and created once', function () {
    $this->registry->register(
        'anica',
        fn () => new FakeAnimeProvider('anica'),
        fn () => new FakeDeviceOAuthAuthentication,
    );

    expect($this->registry->has('anica'))->toBeTrue()
        ->and($this->registry->retrieval('anica'))->toBeInstanceOf(MediaProvider::class)
        ->and($this->registry->retrieval('anica'))->toBe($this->registry->retrieval('anica'))
        ->and($this->registry->authentication('anica'))->toBeInstanceOf(DeviceOAuthProvider::class)
        ->and($this->registry->authenticationType('anica'))->toBe(AuthenticationType::DeviceOAuth);
});

test('class names are resolved through the container', function () {
    $this->registry->register('fake', FakeAnimeProvider::class, FakeDeviceOAuthAuthentication::class);

    expect($this->registry->retrieval('fake'))->toBeInstanceOf(FakeAnimeProvider::class)
        ->and($this->registry->authentication('fake'))->toBeInstanceOf(FakeDeviceOAuthAuthentication::class);
});

test('each provider declares its own capabilities', function () {
    $this->registry->register(
        'anica',
        fn () => new FakeAnimeProvider('anica', new ProviderCapabilities(
            listFields: [ListField::Status, ListField::EpisodesWatched, ListField::Notes],
            authenticationFeatures: [AuthenticationFeature::CredentialRenewal, AuthenticationFeature::ExpiryReporting],
        )),
        fn () => new FakeRenewableDeviceOAuthAuthentication,
    );
    $this->registry->register(
        'mock',
        fn () => new FakeAnimeProvider('mock', new ProviderCapabilities([ListField::Score])),
        fn () => new FakePersonalAccessTokenAuthentication,
    );

    expect($this->registry->capabilities('anica')->supportsListField(ListField::Score))->toBeFalse()
        ->and($this->registry->capabilities('anica')->supportsAuthenticationFeature(AuthenticationFeature::CredentialRenewal))->toBeTrue()
        ->and($this->registry->capabilities('mock')->supportsListField(ListField::Score))->toBeTrue()
        ->and($this->registry->capabilities('mock')->supportsAuthenticationFeature(AuthenticationFeature::CredentialRenewal))->toBeFalse()
        ->and($this->registry->identifiers())->toBe(['anica', 'mock']);
});

test('an unregistered provider is reported with a sanitized provider error', function () {
    expect($this->registry->has('missing'))->toBeFalse()
        ->and(fn () => $this->registry->retrieval('missing'))
        ->toThrow(UnknownProviderException::class, 'Provider [missing] is not registered.')
        ->and(new UnknownProviderException)->toBeInstanceOf(ProviderException::class);
});

test('the application registry is built from configuration', function () {
    config(['integrations.providers' => [
        'fake' => ['retrieval' => FakeAnimeProvider::class, 'authentication' => FakePersonalAccessTokenAuthentication::class],
    ]]);
    app()->forgetInstance(ProviderRegistry::class);

    $registry = app(ProviderRegistry::class);

    expect($registry)->toBe(app(ProviderRegistry::class))
        ->and($registry->identifiers())->toBe(['fake'])
        ->and($registry->authenticationType('fake'))->toBe(AuthenticationType::PersonalAccessToken);
});

test('no provider is registered until an integration adds one', function () {
    config()->set('integrations.providers', []);
    app()->forgetInstance(ProviderRegistry::class);

    expect(app(ProviderRegistry::class)->identifiers())->toBe([]);
});

test('a provider that contradicts its own declarations fails when it is first used', function (Closure $retrieval, Closure $authentication, string $message) {
    $this->registry->register('fake', $retrieval, $authentication);

    expect(fn () => $this->registry->retrieval('fake'))->toThrow(LogicException::class, $message);
})->with([
    'identifier differs from registration' => [
        fn () => new FakeAnimeProvider('other'),
        fn () => new FakeDeviceOAuthAuthentication,
        'identifies itself as [other]',
    ],
    'device oauth without the device contract' => [
        fn () => new FakeAnimeProvider('fake'),
        fn () => new FakeAuthenticationProvider(AuthenticationType::DeviceOAuth),
        'does not implement ['.DeviceOAuthProvider::class.']',
    ],
    'personal access token without the token contract' => [
        fn () => new FakeAnimeProvider('fake'),
        fn () => new FakeAuthenticationProvider(AuthenticationType::PersonalAccessToken),
        'does not implement ['.PersonalAccessTokenProvider::class.']',
    ],
    'authorization code without the authorization code contract' => [
        fn () => new FakeAnimeProvider('fake'),
        fn () => new FakeAuthenticationProvider(AuthenticationType::AuthorizationCode),
        'does not implement ['.AuthorizationCodeProvider::class.']',
    ],
    'declared renewal without the renewal contract' => [
        fn () => new FakeAnimeProvider('fake', new ProviderCapabilities(authenticationFeatures: [AuthenticationFeature::CredentialRenewal])),
        fn () => new FakeDeviceOAuthAuthentication,
        'does not implement ['.RenewsCredentials::class.']',
    ],
    'renewal contract without declared renewal' => [
        fn () => new FakeAnimeProvider('fake'),
        fn () => new FakeRenewableDeviceOAuthAuthentication,
        'does not declare credential renewal',
    ],
    'retrieval that is not an anime provider' => [
        fn () => new FakeDeviceOAuthAuthentication,
        fn () => new FakeDeviceOAuthAuthentication,
        'must supply an implementation of ['.MediaProvider::class.']',
    ],
]);

test('a personal access token account is added through the provider contracts', function () {
    $this->registry->register(
        'mock',
        fn () => new FakeAnimeProvider('mock', accounts: ['valid-token' => new RemoteAccount('42', 'watcher')]),
        fn () => new FakePersonalAccessTokenAuthentication,
    );

    $authentication = $this->registry->authentication('mock');
    expect($authentication)->toBeInstanceOf(PersonalAccessTokenProvider::class)
        ->and($authentication)->not->toBeInstanceOf(RenewsCredentials::class);

    $credentials = $authentication->credentialsFor('valid-token');
    $account = $this->registry->retrieval('mock')->fetchAccount($credentials);

    expect($credentials->refreshToken)->toBeNull()
        ->and($credentials->expiresAt)->toBeNull()
        ->and($credentials->scopes)->toBeNull()
        ->and($account->id)->toBe('42')
        ->and($account->username)->toBe('watcher');

    $invalid = $authentication->credentialsFor('revoked-token');

    expect(fn () => $this->registry->retrieval('mock')->fetchAccount($invalid))
        ->toThrow(ReauthorizationRequiredException::class);
});

test('the same retrieval contract serves every authentication type', function (Closure $authentication, ProviderCredentials $credentials) {
    $list = new MediaList([new MediaEntry('1535', 'Death Note')]);

    $this->registry->register(
        'fake',
        fn () => new FakeAnimeProvider('fake', accounts: ['token' => new RemoteAccount('42', 'watcher')], lists: ['token' => $list]),
        $authentication,
    );

    expect($this->registry->retrieval('fake')->fetchList($credentials))->toBe($list);
})->with([
    'device oauth' => [
        fn () => new FakeDeviceOAuthAuthentication,
        new ProviderCredentials('token', 'refresh-token', CarbonImmutable::parse('2026-12-04')),
    ],
    'personal access token' => [
        fn () => new FakePersonalAccessTokenAuthentication,
        new ProviderCredentials('token'),
    ],
]);

test('a provider\'s logo is its image in the public folder, when there is one', function (string $identifier, bool $hasLogo) {
    expect($this->registry->logo($identifier))->toBe($hasLogo ? asset("{$identifier}.png") : null);
})->with([
    'a provider with a logo' => ['anica', true],
    'a provider without one' => ['retired', false],
    'an identifier that climbs out of the folder and back in' => ['../public/anica', false],
    'an identifier that is a path to a real image' => ['build/../anica', false],
    'an empty identifier' => ['', false],
]);

test('the display name is the provider\'s own name, or the identifier once the provider is gone', function () {
    $this->registry->register('anica', fn () => new FakeAnimeProvider('anica'), fn () => new FakeDeviceOAuthAuthentication);

    expect($this->registry->displayName('anica'))->toBe($this->registry->retrieval('anica')->name())
        ->and($this->registry->displayName('retired'))->toBe('retired');
});
