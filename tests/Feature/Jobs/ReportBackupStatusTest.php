<?php

use App\Backup\BackupSettings;
use App\Enums\BackupSchedule;
use App\Jobs\ReportBackupStatus;
use App\Models\Connection;
use App\Models\Credential;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Create a connected Anica account that can report.
 *
 * @param  array<string, mixed>  $attributes
 */
function anicaAccountThatCanReport(array $attributes = []): Connection
{
    $connection = Connection::factory()->create(array_merge(['provider' => 'anica'], $attributes));
    Credential::factory()->for($connection)->create(['scopes' => ['public:read', 'account:read', 'anicpy:status']]);

    return $connection;
}

/**
 * Run the job as the queue does, on its given attempt, and return the job to ask what became of it.
 */
function runReportOnAttempt(ReportBackupStatus $job, int $attempt = 1): ReportBackupStatus
{
    $job->withFakeQueueInteractions();
    $job->job->attempts = $attempt;

    app()->call([$job, 'handle']);

    return $job;
}

beforeEach(function () {
    app(BackupSettings::class)->saveReportsStatusToAnica(true);
    Http::preventStrayRequests();
});

test('reports the outcome of a backup and the schedule of the account', function () {
    Http::fake(['api.default.test/v1/anicpy/status' => Http::response([], 200)]);
    $connection = anicaAccountThatCanReport(['schedule' => BackupSchedule::Monthly]);

    runReportOnAttempt(new ReportBackupStatus($connection, false, BackupSchedule::Monthly))->assertNotReleased();

    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => $request->data() === ['status' => 'failed', 'interval' => 'monthly']);
});

test('reports nothing when reporting is off, even for a report that was queued while it was on', function () {
    app(BackupSettings::class)->saveReportsStatusToAnica(false);
    $connection = anicaAccountThatCanReport();

    runReportOnAttempt(new ReportBackupStatus($connection, true, BackupSchedule::Weekly));

    Http::assertNothingSent();
});

test('reports nothing for an account that is no longer connected or is not an Anica account', function (array $attributes) {
    $connection = anicaAccountThatCanReport($attributes);

    runReportOnAttempt(new ReportBackupStatus($connection, true, BackupSchedule::Weekly));

    Http::assertNothingSent();
})->with([
    'a disconnected account' => [['status' => 'disconnected']],
    'an account that must be authorized again' => [['status' => 'reauthorization_required']],
    'an account of another provider' => [['provider' => 'anilist']],
]);

test('tries again after the wait Anica asks for, or a growing one when it says nothing', function (callable $respond, int $attempt, int $expectedDelay) {
    Http::fake(['api.default.test/v1/anicpy/status' => $respond]);
    $connection = anicaAccountThatCanReport();

    $job = runReportOnAttempt(new ReportBackupStatus($connection, true, BackupSchedule::Weekly), $attempt);

    $job->assertReleased(delay: $expectedDelay);
})->with([
    'rate limited, as long as Anica asks' => [fn () => Http::response([], 429, ['Retry-After' => '45']), 1, 45],
    'a server error on the first try' => [fn () => Http::response([], 500), 1, 30],
    'no connection on the second try' => [fn () => throw new ConnectionException('Could not resolve host'), 2, 120],
    'a server error on the third try' => [fn () => Http::response([], 503), 3, 600],
]);

test('drops the report quietly after the last try instead of failing', function () {
    Log::spy();
    Http::fake(['api.default.test/v1/anicpy/status' => Http::response([], 503)]);
    $connection = anicaAccountThatCanReport();

    $job = runReportOnAttempt(new ReportBackupStatus($connection, true, BackupSchedule::Weekly), ReportBackupStatus::MAX_ATTEMPTS);

    $job->assertNotReleased()->assertNotFailed();
    Log::shouldHaveReceived('warning')->once();
});

test('does not try again a report that Anica refuses', function () {
    Http::fake(['api.default.test/v1/anicpy/status' => Http::response([], 403)]);
    $connection = anicaAccountThatCanReport();

    runReportOnAttempt(new ReportBackupStatus($connection, true, BackupSchedule::Weekly))->assertNotReleased()->assertNotFailed();

    Http::assertSentCount(1);
});
