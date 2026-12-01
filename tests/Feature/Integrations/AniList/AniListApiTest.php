<?php

use App\Integrations\AniList\AniListApi;
use App\Integrations\Data\ProviderCredentials;
use App\Integrations\Exceptions\ProviderException;
use App\Integrations\Exceptions\ReauthorizationRequiredException;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Support\AniListFixtures;

function aniListQuery(?CarbonInterface $giveUpAt = null): array
{
    return app(AniListApi::class)->query('query { Viewer { id name } }', [], new ProviderCredentials('secret-token-value'), $giveUpAt);
}

test('makes one request and waits for nothing when AniList answers', function () {
    AniListFixtures::fakeAnswers([[AniListFixtures::viewer()]]);

    expect(aniListQuery())->toBe(['Viewer' => ['id' => 4242, 'name' => 'akira']]);
    Http::assertSentCount(1);
    Sleep::assertNeverSlept();
});

test('waits out the Retry-After seconds of a 429 and repeats the same request', function () {
    AniListFixtures::fakeAnswers([[[], 429, ['Retry-After' => '7']], [AniListFixtures::viewer()]]);

    aniListQuery();

    Sleep::assertSequence([Sleep::for(7)->seconds()]);
    Http::assertSentCount(2);
    $recorded = Http::recorded()->map(fn (array $pair) => [$pair[0]->body(), $pair[0]->header('Authorization')])->all();
    expect($recorded[1])->toBe($recorded[0]);
});

test('reads a Retry-After given as an HTTP date', function () {
    $this->freezeSecond();
    AniListFixtures::fakeAnswers([[[], 429, ['Retry-After' => gmdate('D, d M Y H:i:s \G\M\T', now()->addSeconds(3)->getTimestamp())]], [AniListFixtures::viewer()]]);

    aniListQuery();

    Sleep::assertSequence([Sleep::for(3)->seconds()]);
});

test('waits a minute when a 429 names no usable delay', function (array $headers) {
    AniListFixtures::fakeAnswers([[[], 429, $headers], [AniListFixtures::viewer()]]);

    aniListQuery();

    Sleep::assertSequence([Sleep::for(60)->seconds()]);
})->with([
    'no header' => [[]],
    'a header that is not a delay' => [['Retry-After' => 'soon']],
]);

test('gives up after three attempts at a rate limit instead of asking forever', function () {
    AniListFixtures::fakeAnswers([[[], 429, ['Retry-After' => '7']], [[], 429, ['Retry-After' => '7']], [[], 429, ['Retry-After' => '7']]]);

    expect(fn () => aniListQuery())->toThrow(ProviderException::class, 'AniList is limiting the rate of requests. Try again in a minute.');
    Http::assertSentCount(3);
    Sleep::assertSequence([Sleep::for(7)->seconds(), Sleep::for(7)->seconds()]);
});

test('does not wait for longer than a backup holds a worker for', function () {
    AniListFixtures::fakeAnswers([[[], 429, ['Retry-After' => '91']]]);

    expect(fn () => aniListQuery())->toThrow(ProviderException::class, 'asked for a longer wait than a backup holds for');
    Http::assertSentCount(1);
    Sleep::assertNeverSlept();
});

test('repeats a request that did not get through or met a server error, pausing a little longer each time', function () {
    AniListFixtures::fakeAnswers([null, [[], 502], [AniListFixtures::viewer()]]);

    expect(aniListQuery())->toBe(['Viewer' => ['id' => 4242, 'name' => 'akira']]);
    Http::assertSentCount(3);
    Sleep::assertSequence([Sleep::for(2)->seconds(), Sleep::for(5)->seconds()]);
});

test('repeats a request after any server error', function (int $status) {
    AniListFixtures::fakeAnswers([[[], $status], [AniListFixtures::viewer()]]);

    aniListQuery();

    Http::assertSentCount(2);
    Sleep::assertSequence([Sleep::for(2)->seconds()]);
})->with([500, 502, 503, 504, 520]);

test('gives up after three attempts and says what went wrong', function (array $answers, string $message) {
    AniListFixtures::fakeAnswers($answers);

    expect(fn () => aniListQuery())->toThrow(ProviderException::class, $message);
    Http::assertSentCount(3);
    Sleep::assertSequence([Sleep::for(2)->seconds(), Sleep::for(5)->seconds()]);
})->with([
    'AniList that cannot be reached' => [[null, null, null], 'AniList could not be reached.'],
    'a server error' => [[[[], 500], [[], 500], [[], 500]], 'AniList responded with HTTP 500.'],
    'a server error after one that did not get through' => [[null, [[], 503], [[], 503]], 'AniList responded with HTTP 503.'],
]);

test('repeats nothing that is an answer rather than an accident', function (array $answer, string $exception, string $message) {
    AniListFixtures::fakeAnswers([$answer]);

    expect(fn () => aniListQuery())->toThrow($exception, $message);
    Http::assertSentCount(1);
    Sleep::assertNeverSlept();
})->with([
    'a rejected token' => [[['errors' => [['message' => 'Unauthorized.', 'status' => 401]]], 401], ReauthorizationRequiredException::class, 'AniList rejected the access token.'],
    'an invalid token reported with another status' => [[['errors' => [['message' => 'Invalid token', 'status' => 400]], 'data' => null], 400], ReauthorizationRequiredException::class, 'AniList rejected the access token.'],
    'an invalid token reported with a server error' => [[['errors' => [['message' => 'Invalid token']]], 500], ReauthorizationRequiredException::class, 'AniList rejected the access token.'],
    'a request that is not found' => [[[], 404], ProviderException::class, 'AniList responded with HTTP 404.'],
    'an error AniList reports for the query' => [[['errors' => [['message' => 'Validation error.', 'status' => 400]], 'data' => null], 200], ProviderException::class, 'AniList reported an error for the request.'],
    'a response that is not a GraphQL result' => [[['unexpected' => true], 200], ProviderException::class, 'AniList returned a response that could not be read.'],
]);

test('does not start a wait that would pass the time its caller has to be done', function () {
    $this->freezeSecond();
    AniListFixtures::fakeAnswers([[[], 429, ['Retry-After' => '30']]]);

    expect(fn () => aniListQuery(now()->addSeconds(30)))->toThrow(ProviderException::class, 'AniList is limiting the rate of requests. Try again in a minute.');
    Http::assertSentCount(1);
    Sleep::assertNeverSlept();
});

test('does wait when the repetition would still be in time', function () {
    $this->freezeSecond();
    AniListFixtures::fakeAnswers([[[], 429, ['Retry-After' => '30']], [AniListFixtures::viewer()]]);

    aniListQuery(now()->addSeconds(31));

    Http::assertSentCount(2);
    Sleep::assertSequence([Sleep::for(30)->seconds()]);
});
