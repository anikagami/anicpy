<?php

use App\Enums\LogLevel;
use App\Logs\LogException;
use App\Logs\LogReader;
use Illuminate\Support\Facades\Storage;
use Tests\Support\LogLines;

test('lists the log files in the logs folder, the most recently written first', function () {
    Storage::fake('logs');
    $disk = Storage::disk('logs');
    $disk->put('laravel-2026-11-29.log', 'old');
    $disk->put('laravel-2026-11-30.log', 'newer');
    $disk->put('notes.txt', 'not a log');
    $disk->put('archive/laravel-2026-01-01.log', 'in a folder');
    touch($disk->path('laravel-2026-11-29.log'), 1_000);
    touch($disk->path('laravel-2026-11-30.log'), 2_000);

    $files = app(LogReader::class)->files();

    expect($files->pluck('name')->all())->toBe(['laravel-2026-11-30.log', 'laravel-2026-11-29.log'])
        ->and($files->first()->sizeBytes)->toBe(5);
});

test('finds only the files it lists', function () {
    Storage::fake('logs');
    Storage::disk('logs')->put('laravel.log', LogLines::entry('info', 'Started'));
    Storage::disk('logs')->put('notes.txt', 'not a log');
    $reader = app(LogReader::class);

    expect($reader->find('laravel.log')?->name)->toBe('laravel.log')
        ->and($reader->find('notes.txt'))->toBeNull()
        ->and($reader->find('../.env'))->toBeNull()
        ->and($reader->find('missing.log'))->toBeNull();
});

test('splits each entry into its time, environment, level, summary and details, newest first', function () {
    Storage::fake('logs');
    Storage::disk('logs')->put('laravel.log',
        LogLines::entry('info', 'Backup finished', '2026-11-30 10:00:00', environment: 'local')
        .LogLines::entry('error', 'Request failed {"status":503}', '2026-11-30 11:00:00', "[stacktrace]\n#0 /app/Job.php(12): fail()\n#1 {main}")
    );
    $reader = app(LogReader::class);

    $excerpt = $reader->excerpt($reader->find('laravel.log'), null, '', 10);

    expect($excerpt->entries)->toHaveCount(2)
        ->and($excerpt->hasMore)->toBeFalse()
        ->and($excerpt->partial)->toBeFalse()
        ->and($excerpt->entries[0]->time)->toBe('2026-11-30 11:00:00')
        ->and($excerpt->entries[0]->environment)->toBe('production')
        ->and($excerpt->entries[0]->level)->toBe(LogLevel::Error)
        ->and($excerpt->entries[0]->summary)->toBe('Request failed {"status":503}')
        ->and($excerpt->entries[0]->details)->toBe("[stacktrace]\n#0 /app/Job.php(12): fail()\n#1 {main}")
        ->and($excerpt->entries[1]->time)->toBe('2026-11-30 10:00:00')
        ->and($excerpt->entries[1]->environment)->toBe('local')
        ->and($excerpt->entries[1]->level)->toBe(LogLevel::Info)
        ->and($excerpt->entries[1]->summary)->toBe('Backup finished')
        ->and($excerpt->entries[1]->details)->toBeNull();
});

test('shortens a very long first line and keeps the whole entry as its details', function () {
    Storage::fake('logs');
    Storage::disk('logs')->put('laravel.log', LogLines::entry('warning', str_repeat('a', 300)));
    $reader = app(LogReader::class);

    $entry = $reader->excerpt($reader->find('laravel.log'), null, '', 10)->entries[0];

    expect($entry->summary)->toBe(str_repeat('a', 240).'…')
        ->and($entry->details)->toBe(str_repeat('a', 300));
});

test('cuts off the details of an enormous entry', function () {
    Storage::fake('logs');
    Storage::disk('logs')->put('laravel.log', LogLines::entry('error', 'Dump', details: str_repeat('b', 30000)));
    $reader = app(LogReader::class);

    $entry = $reader->excerpt($reader->find('laravel.log'), null, '', 10)->entries[0];

    expect($entry->details)->toBe(str_repeat('b', 20000).'…');
});

test('lists only the entries of the level asked for', function () {
    Storage::fake('logs');
    Storage::disk('logs')->put('laravel.log',
        LogLines::entry('info', 'Started')
        .LogLines::entry('error', 'Disk is full')
        .LogLines::entry('warning', 'Disk is almost full')
    );
    $reader = app(LogReader::class);

    $excerpt = $reader->excerpt($reader->find('laravel.log'), LogLevel::Error, '', 10);

    expect(array_column($excerpt->entries, 'summary'))->toBe(['Disk is full']);
});

test('finds text in the summary and in the details, whatever its case', function () {
    Storage::fake('logs');
    Storage::disk('logs')->put('laravel.log',
        LogLines::entry('info', 'Backup finished')
        .LogLines::entry('error', 'Worker crashed', details: 'Timeout in ProviderClient')
    );
    $reader = app(LogReader::class);
    $file = $reader->find('laravel.log');

    expect(array_column($reader->excerpt($file, null, 'BACKUP', 10)->entries, 'summary'))->toBe(['Backup finished'])
        ->and(array_column($reader->excerpt($file, null, ' providerclient ', 10)->entries, 'summary'))->toBe(['Worker crashed'])
        ->and($reader->excerpt($file, null, 'nothing like it', 10)->entries)->toBe([]);
});

test('lists as many entries as asked for and says when there are more', function () {
    Storage::fake('logs');
    Storage::disk('logs')->put('laravel.log', implode('', array_map(fn (int $number): string => LogLines::entry('info', "Entry {$number}"), range(1, 5))));
    $reader = app(LogReader::class);
    $file = $reader->find('laravel.log');

    $first = $reader->excerpt($file, null, '', 2);
    $all = $reader->excerpt($file, null, '', 5);

    expect(array_column($first->entries, 'summary'))->toBe(['Entry 5', 'Entry 4'])
        ->and($first->hasMore)->toBeTrue()
        ->and($all->entries)->toHaveCount(5)
        ->and($all->hasMore)->toBeFalse();
});

test('reads only the end of a file that is larger than the window and says so', function () {
    Storage::fake('logs');
    Storage::disk('logs')->put('laravel.log', LogLines::beyondTheWindow('The oldest entry', 'The newest entry'));
    $reader = app(LogReader::class);

    $excerpt = $reader->excerpt($reader->find('laravel.log'), null, '', PHP_INT_MAX);

    expect($excerpt->partial)->toBeTrue()
        ->and($excerpt->entries[0]->summary)->toBe('The newest entry')
        ->and(array_column($excerpt->entries, 'summary'))->not->toContain('The oldest entry');
});

test('skips text that is not part of an entry', function () {
    Storage::fake('logs');
    Storage::disk('logs')->put('laravel.log', "left over from an entry that was cut in half\n".LogLines::entry('info', 'Started'));
    $reader = app(LogReader::class);

    $excerpt = $reader->excerpt($reader->find('laravel.log'), null, '', 10);

    expect(array_column($excerpt->entries, 'summary'))->toBe(['Started']);
});

test('replaces text that is not valid UTF-8, so that it can be sent to the browser', function () {
    Storage::fake('logs');
    Storage::disk('logs')->put('laravel.log', LogLines::entry('error', "Broken \xB1 byte"));
    $reader = app(LogReader::class);

    $entry = $reader->excerpt($reader->find('laravel.log'), null, '', 10)->entries[0];

    expect(mb_check_encoding($entry->summary, 'UTF-8'))->toBeTrue()
        ->and($entry->summary)->toStartWith('Broken ')->toEndWith(' byte');
});

test('deletes a log file that the application is not writing to', function (array $config, string $name) {
    $disk = Storage::fake('logs');
    config($config);
    $this->travelTo('2026-12-01 10:00:00');
    $disk->put($name, LogLines::entry('info', 'Old news'));
    $reader = app(LogReader::class);

    $emptied = $reader->delete($reader->find($name));

    expect($emptied)->toBeFalse();
    $disk->assertMissing($name);
})->with([
    'yesterday\'s file of a daily log' => [['logging.default' => 'daily'], 'laravel-2026-11-30.log'],
    'the single file when the log is daily' => [['logging.default' => 'daily'], 'laravel.log'],
    'today\'s file when the log goes to stderr' => [['logging.default' => 'stderr'], 'laravel-2026-12-01.log'],
]);

test('empties the file of a log channel in use instead of removing it', function (array $config, string $name) {
    $disk = Storage::fake('logs');
    config($config);
    $this->travelTo('2026-12-01 10:00:00');
    $disk->put($name, LogLines::entry('info', 'Old news'));
    $reader = app(LogReader::class);

    $emptied = $reader->delete($reader->find($name));

    expect($emptied)->toBeTrue()
        ->and($disk->get($name))->toBe('');
})->with([
    'the single file of a single log' => [['logging.default' => 'single'], 'laravel.log'],
    'today\'s file of a daily log' => [['logging.default' => 'daily'], 'laravel-2026-12-01.log'],
    'today\'s file of a daily log in a stack' => [['logging.default' => 'stack', 'logging.channels.stack.channels' => ['stderr', 'daily']], 'laravel-2026-12-01.log'],
]);

test('lets a process that has the emptied file open go on logging to it, with its permissions kept', function () {
    $disk = Storage::fake('logs');
    config(['logging.default' => 'single']);
    $disk->put('laravel.log', LogLines::entry('info', 'Old news'));
    $path = $disk->path('laravel.log');
    chmod($path, 0640);
    $worker = fopen($path, 'a');
    $reader = app(LogReader::class);

    $reader->delete($reader->find('laravel.log'));
    fwrite($worker, "Still logging\n");
    fclose($worker);
    clearstatcache();

    expect(file_get_contents($path))->toBe("Still logging\n")
        ->and(fileperms($path) & 0777)->toBe(0640);
});

test('throws when the file cannot be deleted', function () {
    $disk = Storage::fake('logs');
    config(['logging.default' => 'stderr']);
    $disk->put('laravel.log', LogLines::entry('info', 'Old news'));
    $reader = app(LogReader::class);
    $file = $reader->find('laravel.log');
    chmod($disk->path(''), 0555);

    try {
        expect(fn () => $reader->delete($file))->toThrow(LogException::class, 'The log file could not be deleted.');
    } finally {
        chmod($disk->path(''), 0755);
    }
})->skip(fn () => posix_geteuid() === 0, 'root can delete from a read-only folder');
