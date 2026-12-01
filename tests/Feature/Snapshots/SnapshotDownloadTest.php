<?php

use App\Models\Connection;
use App\Models\Snapshot;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Archives;
use Tests\Support\CanonicalEntries;

beforeEach(function () {
    Storage::fake('backups');
    $this->snapshot = Archives::store(
        Connection::factory()->create(['provider' => 'anica', 'username' => 'Akira K']),
        CanonicalEntries::populatedList(),
        '2026-11-27 03:00:00',
    );
});

test('guests cannot download either format', function (string $routeName) {
    $this->get(route($routeName, $this->snapshot))->assertRedirect(route('login'));
})->with(['snapshots.download', 'snapshots.download.json']);

test('downloads the archive file exactly as stored', function () {
    $this->actingAs(User::factory()->create());

    $response = $this->get(route('snapshots.download', $this->snapshot))->assertOk();

    expect($response->getContent())->toBe(Storage::disk('backups')->get($this->snapshot->path))
        ->and($response->headers->get('Content-Type'))->toBe('application/gzip')
        ->and($response->headers->get('Content-Disposition'))->toContain('attachment')
        ->toContain('anica-akira-k-20261127T030000Z-v0001.json.gz')
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff');
});

test('downloads the decompressed document, which is the same complete JSON', function () {
    $this->actingAs(User::factory()->create());

    $archive = $this->get(route('snapshots.download', $this->snapshot))->assertOk();
    $json = $this->get(route('snapshots.download.json', $this->snapshot))->assertOk();

    expect($json->getContent())->toBe(gzdecode($archive->getContent()))
        ->and(json_decode($json->getContent(), true)['animelist'])->toHaveCount(2)
        ->and($json->headers->get('Content-Type'))->toBe('application/json')
        ->and($json->headers->get('Content-Disposition'))->toContain('anica-akira-k-20261127T030000Z-v0001.json')
        ->not->toContain('.json.gz');
});

test('an unknown snapshot is not found', function (string $routeName) {
    $this->actingAs(User::factory()->create());

    $this->get(route($routeName, ['snapshot' => '00000000-0000-7000-8000-000000000000']))->assertNotFound();
})->with(['snapshots.download', 'snapshots.download.json']);

test('a snapshot whose file is gone is reported as missing', function (string $routeName) {
    $this->actingAs(User::factory()->create());
    Storage::disk('backups')->delete($this->snapshot->path);

    $this->get(route($routeName, $this->snapshot))->assertNotFound();
})->with(['snapshots.download', 'snapshots.download.json']);

test('a file that fails its checksum is never served', function (string $routeName) {
    $this->actingAs(User::factory()->create());
    Storage::disk('backups')->put($this->snapshot->path, 'tampered');

    $this->get(route($routeName, $this->snapshot))->assertStatus(500);
})->with(['snapshots.download', 'snapshots.download.json']);

test('the snapshot index never exposes a URL to the file', function () {
    $this->actingAs(User::factory()->create());

    expect(Snapshot::sole()->toArray())->toHaveKey('path');

    expect($this->get('/storage/'.$this->snapshot->path)->status())->toBeIn([403, 404])
        ->and($this->get('/'.$this->snapshot->path)->status())->toBe(404);
});
