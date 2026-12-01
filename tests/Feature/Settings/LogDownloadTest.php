<?php

use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Tests\Support\LogLines;

beforeEach(function () {
    $this->actingAs(User::factory()->create());
});

test('guests cannot download a log file', function () {
    Storage::fake('logs')->put('laravel.log', LogLines::entry('info', 'Started'));
    auth()->logout();

    $this->get(route('logs.download', 'laravel.log'))->assertRedirect(route('login'));
});

test('downloads a log file as plain text under its own name', function () {
    $contents = LogLines::entry('error', 'Request failed', details: '#0 {main}');
    Storage::fake('logs')->put('laravel-2026-11-30.log', $contents);

    $this->get(route('logs.download', 'laravel-2026-11-30.log'))
        ->assertOk()
        ->assertDownload('laravel-2026-11-30.log')
        ->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertStreamedContent($contents);
});

test('returns 404 for a file that is not one of the log files', function (string $name) {
    $disk = Storage::fake('logs');
    $disk->put('notes.txt', 'private notes');
    $disk->put('.env', 'APP_KEY=secret');

    $this->get(route('logs.download', $name))->assertNotFound();
})->with([
    'a file that is not a log' => 'notes.txt',
    'a hidden file' => '.env',
    'a log file that does not exist' => 'missing.log',
]);
