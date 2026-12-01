<?php

use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\Support\LogLines;

beforeEach(function () {
    $this->actingAs(User::factory()->create());
});

/**
 * Put an older and a newer log file in the logs folder, so that the newer one is the one that opens first.
 */
function putOlderAndNewerLogFiles(): void
{
    $disk = Storage::fake('logs');
    $disk->put('laravel-2026-11-29.log', LogLines::entry('info', 'Message of the older file'));
    $disk->put('laravel-2026-11-30.log', LogLines::entry('info', 'Message of the newer file'));
    touch($disk->path('laravel-2026-11-29.log'), 1_000);
    touch($disk->path('laravel-2026-11-30.log'), 2_000);
}

test('guests cannot open the logs', function () {
    auth()->logout();

    $this->get(route('logs.index'))->assertRedirect(route('login'));
});

test('the settings navigation links to the logs', function () {
    Storage::fake('logs');

    $this->get(route('profile.edit'))
        ->assertOk()
        ->assertSee('href="'.route('logs.index').'"', false);
});

test('says so when there are no log files', function () {
    Storage::fake('logs');

    Livewire::test('pages::settings.logs')
        ->assertSee('There are no log files yet.')
        ->assertDontSeeHtml('data-test="log-entries"');
});

test('opens the newest file first, with its entries newest first', function () {
    $disk = Storage::fake('logs');
    $disk->put('laravel.log', LogLines::entry('info', 'The first message', '2026-11-30 10:00:00').LogLines::entry('info', 'The second message', '2026-11-30 11:00:00'));

    Livewire::test('pages::settings.logs')
        ->assertSet('file', 'laravel.log')
        ->assertSeeInOrder(['The second message', 'The first message']);
});

test('opens another file when it is chosen', function () {
    putOlderAndNewerLogFiles();

    Livewire::test('pages::settings.logs')
        ->assertSee('Message of the newer file')
        ->assertDontSee('Message of the older file')
        ->set('file', 'laravel-2026-11-29.log')
        ->assertSee('Message of the older file')
        ->assertDontSee('Message of the newer file');
});

test('opens the newest file when the name is not one of the log files', function () {
    putOlderAndNewerLogFiles();
    Storage::disk('logs')->put('notes.txt', 'private notes');

    Livewire::test('pages::settings.logs')
        ->set('file', 'notes.txt')
        ->assertSee('Message of the newer file')
        ->assertDontSee('private notes')
        ->set('file', '../../.env')
        ->assertSee('Message of the newer file');
});

test('says that the file has no entries when it is empty', function () {
    Storage::fake('logs')->put('laravel.log', '');

    Livewire::test('pages::settings.logs')->assertSee('This file has no entries.');
});

test('narrows the entries by level', function () {
    Storage::fake('logs')->put('laravel.log', LogLines::entry('info', 'Starting up').LogLines::entry('error', 'Disk is full'));

    Livewire::test('pages::settings.logs')
        ->set('level', 'error')
        ->assertSee('Disk is full')
        ->assertDontSee('Starting up')
        ->set('level', 'not a level')
        ->assertSee('Disk is full')
        ->assertSee('Starting up');
});

test('narrows the entries by what they contain and says when none match', function () {
    Storage::fake('logs')->put('laravel.log', LogLines::entry('info', 'Starting up').LogLines::entry('error', 'Disk is full'));

    Livewire::test('pages::settings.logs')
        ->set('search', 'DISK')
        ->assertSee('Disk is full')
        ->assertDontSee('Starting up')
        ->set('search', 'nothing like it')
        ->assertSee('No entries match.');
});

test('shows the details of an entry', function () {
    Storage::fake('logs')->put('laravel.log', LogLines::entry('error', 'Request failed', details: "[stacktrace]\n#0 /app/Job.php(12): fail()"));

    Livewire::test('pages::settings.logs')
        ->assertSee('Request failed')
        ->assertSee('#0 /app/Job.php(12): fail()');
});

test('lists 50 entries at first and 50 more each time Show more is pressed', function () {
    Storage::fake('logs')->put('laravel.log', implode('', array_map(
        fn (int $number): string => LogLines::entry('info', sprintf('Entry %03d', $number)),
        range(1, 120),
    )));

    Livewire::test('pages::settings.logs')
        ->assertSet('limit', 50)
        ->assertSee('Entry 120')
        ->assertSee('Entry 071')
        ->assertDontSee('Entry 070')
        ->assertSee('Show more')
        ->call('showMore')
        ->assertSet('limit', 100)
        ->assertSee('Entry 021')
        ->assertDontSee('Entry 020')
        ->call('showMore')
        ->assertSee('Entry 001')
        ->assertDontSee('Show more');
});

test('starts again from the newest entries when the entries are narrowed', function () {
    Storage::fake('logs')->put('laravel.log', LogLines::entry('info', 'Starting up'));

    Livewire::test('pages::settings.logs')
        ->call('showMore')
        ->assertSet('limit', 100)
        ->set('level', 'info')
        ->assertSet('limit', 50)
        ->call('showMore')
        ->set('search', 'start')
        ->assertSet('limit', 50)
        ->call('showMore')
        ->set('file', 'laravel.log')
        ->assertSet('limit', 50);
});

test('does not let the browser change how many entries are listed', function () {
    Storage::fake('logs')->put('laravel.log', LogLines::entry('info', 'Starting up'));

    expect(fn () => Livewire::test('pages::settings.logs')->set('limit', 100000))
        ->toThrow(CannotUpdateLockedPropertyException::class);
});

test('says when a file is too large to be listed in full', function () {
    Storage::fake('logs')->put('laravel.log', LogLines::beyondTheWindow('The oldest entry', 'The newest entry'));

    Livewire::test('pages::settings.logs')
        ->assertSee('This file is large, so only its last 5 MB are listed.')
        ->assertSee('The newest entry');
});

test('links to the download of the open file', function () {
    putOlderAndNewerLogFiles();

    Livewire::test('pages::settings.logs')
        ->assertSeeHtml('href="'.route('logs.download', 'laravel-2026-11-30.log').'"')
        ->set('file', 'laravel-2026-11-29.log')
        ->assertSeeHtml('href="'.route('logs.download', 'laravel-2026-11-29.log').'"');
});

test('shows the text of an entry as text, never as markup', function () {
    Storage::fake('logs')->put('laravel.log', LogLines::entry('error', '<script>alert("x")</script>', details: '<img src=x onerror=alert(1)>'));

    Livewire::test('pages::settings.logs')
        ->assertSee('<script>alert("x")</script>')
        ->assertDontSeeHtml('<script>alert("x")</script>')
        ->assertDontSeeHtml('<img src=x onerror=alert(1)>');
});

test('deletes the open file once it is confirmed and opens the newest one that is left', function () {
    putOlderAndNewerLogFiles();
    config(['logging.default' => 'stderr']);

    Livewire::test('pages::settings.logs')
        ->assertSee('The file and everything in it is permanently deleted.')
        ->assertSee('Delete file')
        ->assertDontSee('is emptied and not removed')
        ->call('deleteFile', 'laravel-2026-11-30.log')
        ->assertSet('file', 'laravel-2026-11-29.log')
        ->assertSee('Message of the older file')
        ->assertDispatched('toast-show');

    Storage::disk('logs')->assertMissing('laravel-2026-11-30.log');
    Storage::disk('logs')->assertExists('laravel-2026-11-29.log');
});

test('empties the open file instead when anicpy is writing to it, and stays on it', function () {
    $disk = Storage::fake('logs');
    config(['logging.default' => 'daily']);
    $this->travelTo('2026-12-01 10:00:00');
    $disk->put('laravel-2026-12-01.log', LogLines::entry('info', 'Message of today'));

    Livewire::test('pages::settings.logs')
        ->assertSee('anicpy is writing to this file right now, so it is emptied and not removed.')
        ->assertSee('Empty file')
        ->call('deleteFile', 'laravel-2026-12-01.log')
        ->assertSet('file', 'laravel-2026-12-01.log')
        ->assertSee('This file has no entries.')
        ->assertDispatched('toast-show');

    expect($disk->get('laravel-2026-12-01.log'))->toBe('');
});

test('deletes nothing for a name that is not one of the log files', function (string $name) {
    $disk = Storage::fake('logs');
    $disk->put('laravel.log', LogLines::entry('info', 'Started'));
    $disk->put('notes.txt', 'private notes');
    config(['logging.default' => 'stderr']);

    Livewire::test('pages::settings.logs')
        ->call('deleteFile', $name)
        ->assertHasNoErrors();

    $disk->assertExists('laravel.log');
    $disk->assertExists('notes.txt');
})->with([
    'a file that is not a log' => 'notes.txt',
    'a path outside the folder' => '../.env',
    'a log file that is already gone' => 'missing.log',
]);
