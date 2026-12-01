<?php

use App\Enums\BackupSchedule;
use App\Enums\ConnectionStatus;
use App\Integrations\Anica\AnicaStatusReporter;
use App\Integrations\Anica\StatusReportDelayed;
use App\Models\Connection;
use App\Models\Credential;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Create an Anica account whose credentials were granted the given scopes.
 *
 * @param  list<string>  $scopes
 */
function reportingAccount(array $scopes = ['public:read', 'account:read', 'anicpy:status'], string $token = 'access-token-1'): Connection
{
    $connection = Connection::factory()->create(['provider' => 'anica']);
    Credential::factory()->for($connection)->create(['token' => $token, 'scopes' => $scopes]);

    return $connection;
}

test('reports the outcome and the interval to Anica with the account\'s own token', function (bool $succeeded, BackupSchedule $schedule, string $status, string $interval) {
    Http::preventStrayRequests();
    Http::fake(['api.default.test/v1/anicpy/status' => Http::response(['data' => ['health' => 'healthy']], 201)]);
    $connection = reportingAccount();

    app(AnicaStatusReporter::class)->report($connection, $succeeded, $schedule);

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && $request->url() === 'https://api.default.test/v1/anicpy/status'
        && $request->hasHeader('Authorization', 'Bearer access-token-1')
        && $request->hasHeader('Accept', 'application/json')
        && $request->isJson()
        && $request->data() === ['status' => $status, 'interval' => $interval]);
})->with([
    'a successful weekly backup' => [true, BackupSchedule::Weekly, 'success', 'weekly'],
    'a failed backup every two weeks' => [false, BackupSchedule::EveryTwoWeeks, 'failed', 'biweekly'],
    'a successful monthly backup' => [true, BackupSchedule::Monthly, 'success', 'monthly'],
    'a failed manual backup' => [false, BackupSchedule::Manual, 'failed', 'manual'],
]);

test('sends nothing for an account that was not granted the status scope', function () {
    Http::preventStrayRequests();
    $connection = reportingAccount(['account:read']);

    app(AnicaStatusReporter::class)->report($connection, true, BackupSchedule::Weekly);

    Http::assertNothingSent();
});

test('knows from the stored credentials whether an account can report', function (array $scopes, bool $expected) {
    expect(app(AnicaStatusReporter::class)->canReport(reportingAccount($scopes)))->toBe($expected);
})->with([
    'the full set' => [['public:read', 'account:read', 'anicpy:status'], true],
    'an account authorized before the status scope existed' => [['account:read'], false],
    'no scopes recorded' => [[], false],
]);

test('sends nothing and leaves the account to be reauthorized when its credentials cannot be renewed', function () {
    Http::preventStrayRequests();
    $connection = Connection::factory()->create(['provider' => 'anica']);
    Credential::factory()->for($connection)->expired()->create(['refresh_token' => null, 'scopes' => ['public:read', 'account:read', 'anicpy:status']]);

    app(AnicaStatusReporter::class)->report($connection, true, BackupSchedule::Weekly);

    Http::assertNothingSent();
    expect($connection->fresh()->status)->toBe(ConnectionStatus::ReauthorizationRequired);
});

test('asks for another try when Anica cannot be reached or fails', function (callable $respond) {
    Http::fake(['api.default.test/v1/anicpy/status' => $respond]);

    expect(fn () => app(AnicaStatusReporter::class)->report(reportingAccount(), true, BackupSchedule::Weekly))
        ->toThrow(StatusReportDelayed::class);
})->with([
    'no connection' => [fn () => throw new ConnectionException('Could not resolve host')],
    'a server error' => [fn () => Http::response([], 500)],
    'an unavailable service' => [fn () => Http::response([], 503)],
]);

test('asks to wait as long as Anica says when it rate limits the report, but never longer than 15 minutes', function (string $retryAfter, ?int $expected) {
    Http::fake(['api.default.test/v1/anicpy/status' => Http::response([], 429, ['Retry-After' => $retryAfter])]);

    try {
        app(AnicaStatusReporter::class)->report(reportingAccount(), true, BackupSchedule::Weekly);
    } catch (StatusReportDelayed $delayed) {
        expect($delayed->retryAfter)->toBe($expected);

        return;
    }

    $this->fail('A rate limited report was not delayed.');
})->with([
    'a few seconds' => ['30', 30],
    'a long wait' => ['86400', 900],
    'a date instead of seconds' => ['Wed, 21 Oct 2026 07:28:00 GMT', null],
    'no header' => ['', null],
]);

test('drops a report that Anica refuses outright, noting the status but never the token', function (int $status) {
    Log::spy();
    Http::fake(['api.default.test/v1/anicpy/status' => Http::response(['message' => 'No.'], $status)]);
    $connection = reportingAccount(token: 'secret-access-token');

    app(AnicaStatusReporter::class)->report($connection, true, BackupSchedule::Weekly);

    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context) => $context === ['connection' => $connection->uuid, 'status' => $status]
        && ! str_contains(json_encode($context), 'secret-access-token'));
    Http::assertSentCount(1);
})->with([
    'a token that is refused' => [401],
    'a missing scope or a suspended account' => [403],
    'an invalid request' => [422],
]);
