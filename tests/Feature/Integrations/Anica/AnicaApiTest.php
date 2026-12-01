<?php

use App\Integrations\Anica\AnicaApi;
use App\Integrations\Data\ProviderCredentials;
use App\Integrations\Exceptions\ProviderException;
use App\Integrations\Exceptions\ReauthorizationRequiredException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

beforeEach(function () {
    config()->set('integrations.anica.api_url', 'https://api.configured.test/v9');
});

function anicaGet(): array
{
    return app(AnicaApi::class)->get('me/animelist', new ProviderCredentials('secret-token-value'), ['page' => 1]);
}

test('returns the decoded body of a 200 response', function () {
    Http::preventStrayRequests();
    Http::fake(['api.configured.test/v9/me/animelist*' => Http::response(['data' => []])]);

    expect(anicaGet())->toBe(['data' => []]);
});

test('requires reauthorization when Anica rejects the access token', function () {
    Http::preventStrayRequests();
    Http::fake(['api.configured.test/v9/me/animelist*' => Http::response(['message' => 'Unauthenticated.'], 401)]);

    expect(fn () => anicaGet())->toThrow(ReauthorizationRequiredException::class, 'Anica rejected the access token.');
});

test('requires reauthorization for a missing scope and names the scope Anica asks for', function (array $headers, string $scope) {
    Http::preventStrayRequests();
    Http::fake(['api.configured.test/v9/me/animelist*' => Http::response(['message' => 'Forbidden.'], 403, $headers)]);

    expect(fn () => anicaGet())->toThrow(
        ReauthorizationRequiredException::class,
        "Anica refused the request because the access token lacks the required scope ({$scope}). Authorize the account again.",
    );
})->with([
    'a scope in WWW-Authenticate' => [['WWW-Authenticate' => 'Bearer realm="anica", error="insufficient_scope", scope="account:read public:read"'], 'account:read public:read'],
    'no WWW-Authenticate header' => [[], 'account:read'],
    'a header without a scope' => [['WWW-Authenticate' => 'Bearer error="insufficient_scope"'], 'account:read'],
    'a blank scope' => [['WWW-Authenticate' => 'Bearer scope=" "'], 'account:read'],
    'a scope that does not look like one' => [['WWW-Authenticate' => 'Bearer scope="<script>alert(1)</script>"'], 'account:read'],
]);

test('fails without retrying when Anica rejects the request as invalid, without repeating its body', function () {
    Http::preventStrayRequests();
    Http::fake(['api.configured.test/v9/me/animelist*' => Http::response(['message' => 'The per page field is secret-token-value.', 'errors' => ['per_page' => ['bad']]], 422)]);

    $thrown = null;

    try {
        anicaGet();
    } catch (ProviderException $exception) {
        $thrown = $exception;
    }

    expect($thrown)->toBeInstanceOf(ProviderException::class)
        ->not->toBeInstanceOf(ReauthorizationRequiredException::class)
        ->and($thrown->getMessage())->toBe('Anica rejected the request as invalid (HTTP 422).');
    Http::assertSentCount(1);
});

test('only a 200 response is a success', function (int $status) {
    Http::preventStrayRequests();
    Http::fake(['api.configured.test/v9/me/animelist*' => Http::response(['data' => []], $status)]);

    expect(fn () => anicaGet())->toThrow(ProviderException::class, "Anica responded with HTTP {$status}.");
})->with([201, 202, 204, 206, 301, 404, 500, 503]);

test('waits out the Retry-After seconds of a 429 and repeats the same request', function () {
    Sleep::fake();
    Http::preventStrayRequests();
    Http::fake(['api.configured.test/v9/me/animelist*' => Http::sequence()
        ->push(['message' => 'Too Many Attempts.'], 429, ['Retry-After' => '7'])
        ->push(['data' => ['ok']])]);

    $body = anicaGet();

    expect($body)->toBe(['data' => ['ok']]);
    Sleep::assertSequence([Sleep::for(7)->seconds()]);
    Http::assertSentCount(2);
    $recorded = Http::recorded()->map(fn (array $pair) => [$pair[0]->url(), $pair[0]->header('Authorization')])->all();
    expect($recorded[1])->toBe($recorded[0]);
});

test('reads a Retry-After given as an HTTP date', function () {
    $this->freezeSecond();
    Sleep::fake();
    Http::preventStrayRequests();
    Http::fake(['api.configured.test/v9/me/animelist*' => Http::sequence()
        ->push([], 429, ['Retry-After' => gmdate('D, d M Y H:i:s \G\M\T', now()->addSeconds(3)->getTimestamp())])
        ->push(['data' => []])]);

    anicaGet();

    Sleep::assertSequence([Sleep::for(3)->seconds()]);
});

test('waits a short default when a 429 names no usable delay', function (array $headers) {
    Sleep::fake();
    Http::preventStrayRequests();
    Http::fake(['api.configured.test/v9/me/animelist*' => Http::sequence()
        ->push([], 429, $headers)
        ->push(['data' => []])]);

    anicaGet();

    Sleep::assertSequence([Sleep::for(5)->seconds()]);
})->with([
    'no header' => [[]],
    'a header that is not a delay' => [['Retry-After' => 'soon']],
]);

test('gives up after repeated 429 responses instead of retrying forever', function () {
    Sleep::fake();
    Http::preventStrayRequests();
    Http::fake(['api.configured.test/v9/me/animelist*' => Http::response([], 429, ['Retry-After' => '1'])]);

    expect(fn () => anicaGet())->toThrow(ProviderException::class, 'Anica is rate limiting requests. Try again later.');

    Http::assertSentCount(4);
    Sleep::assertSleptTimes(3);
});

test('does not hold a worker for a Retry-After longer than a backup waits', function (string $delay) {
    Sleep::fake();
    Http::preventStrayRequests();
    Http::fake(['api.configured.test/v9/me/animelist*' => Http::response([], 429, ['Retry-After' => $delay])]);

    expect(fn () => anicaGet())->toThrow(ProviderException::class, 'asked for a longer wait than a backup holds for');

    Http::assertSentCount(1);
    Sleep::assertNeverSlept();
})->with([
    'just over the limit' => ['121'],
    'an hour' => ['3600'],
    'an absurd number' => ['99999999999999999999'],
]);

test('sends the request again only after the delay has been waited', function () {
    $events = [];
    Sleep::fake();
    Sleep::whenFakingSleep(function () use (&$events) {
        $events[] = 'wait';
    });
    Http::preventStrayRequests();
    Http::fake(['api.configured.test/v9/me/animelist*' => function () use (&$events) {
        $events[] = 'request';

        return count($events) === 1 ? Http::response([], 429, ['Retry-After' => '2']) : Http::response(['data' => []]);
    }]);

    anicaGet();

    expect($events)->toBe(['request', 'wait', 'request']);
});
