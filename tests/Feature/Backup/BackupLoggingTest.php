<?php

use App\Backup\BackupService;
use App\Enums\BackupRunStatus;
use App\Enums\BackupTrigger;
use App\Models\Connection;
use App\Models\Credential;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Monolog\Handler\TestHandler;

beforeEach(function () {
    config()->set('integrations.anica.issuer_url', 'https://issuer.configured.test');
    config()->set('integrations.anica.api_url', 'https://api.configured.test/v9');
    config()->set('logging.default', 'captured');
    config()->set('logging.channels.captured', ['driver' => 'monolog', 'handler' => TestHandler::class]);
    Storage::fake('backups');
});

test('what a failed backup writes to the log never contains the account\'s tokens', function (Closure $fault, bool $expired) {
    ini_set('zend.exception_ignore_args', '0');
    Http::preventStrayRequests();
    Http::fake([
        'api.configured.test/v9/me/animelist*' => $fault,
        'issuer.configured.test/oauth2/token' => $fault,
    ]);
    $connection = Connection::factory()->create(['provider' => 'anica']);
    $credential = Credential::factory()->for($connection);
    ($expired ? $credential->expired() : $credential)->create(['token' => 'secret-access-token', 'refresh_token' => 'secret-refresh-token']);

    $run = app(BackupService::class)->run($connection, BackupTrigger::Scheduled);

    $records = Log::channel('captured')->getLogger()->getHandlers()[0]->getRecords();
    $logged = collect($records)->map(fn ($record) => $record->message.json_encode($record->context['exception'] ?? null).(string) ($record->context['exception'] ?? ''))->implode("\n");

    expect($run->status)->toBe(BackupRunStatus::Failed)
        ->and($run->error)->not->toContain('secret-')
        ->and($records)->not->toBeEmpty()
        ->and($logged)->not->toContain('secret-access-token')
        ->and($logged)->not->toContain('secret-refresh-token');
})->with([
    'an unexpected error while renewing' => [fn (Request $request) => throw new RuntimeException('the renewal blew up'), true],
    'an unexpected error while reading the list' => [fn (Request $request) => throw new RuntimeException('the list blew up'), false],
]);
