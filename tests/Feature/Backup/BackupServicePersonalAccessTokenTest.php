<?php

use App\Backup\BackupService;
use App\Enums\BackupRunStatus;
use App\Enums\BackupTrigger;
use App\Integrations\Enums\AuthenticationType;
use App\Models\Credential;
use App\Models\ProviderConfiguration;
use App\Models\Snapshot;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CanonicalEntries;
use Tests\Support\ScriptedProvider;

test('backs up two personal access token accounts, each with its own encrypted token and without any OAuth', function () {
    Http::preventStrayRequests();
    Storage::fake('backups');
    $this->travel(5)->years();
    $provider = ScriptedProvider::register('mock-pat');
    $provider->list = CanonicalEntries::populatedList();
    $first = $provider->connection('pat-of-the-first-account');
    $second = $provider->connection('pat-of-the-second-account');

    $firstRun = app(BackupService::class)->run($first, BackupTrigger::Manual);
    $secondRun = app(BackupService::class)->run($second, BackupTrigger::Manual);

    expect($firstRun->status)->toBe(BackupRunStatus::Completed)
        ->and($secondRun->status)->toBe(BackupRunStatus::Completed)
        ->and($provider->tokensUsed)->toBe(['pat-of-the-first-account', 'pat-of-the-second-account'])
        ->and(Snapshot::where('connection_id', $first->id)->sole()->path)->toStartWith("mock-pat/{$first->uuid}/")
        ->and(Snapshot::where('connection_id', $second->id)->sole()->path)->toStartWith("mock-pat/{$second->uuid}/");
    expect(Credential::query()->count())->toBe(2)
        ->and(Credential::query()->pluck('authentication_type')->unique()->all())->toBe([AuthenticationType::PersonalAccessToken])
        ->and(Credential::query()->whereNotNull('refresh_token')->orWhereNotNull('expires_at')->orWhereNotNull('scopes')->count())->toBe(0)
        ->and(DB::table('credentials')->pluck('token')->implode(' '))->not->toContain('pat-of-the')
        ->and(ProviderConfiguration::query()->where('provider', 'mock-pat')->exists())->toBeFalse();
    Http::assertNothingSent();
});
