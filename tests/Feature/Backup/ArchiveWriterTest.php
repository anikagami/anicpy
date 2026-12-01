<?php

use App\Backup\ArchiveException;
use App\Backup\ArchiveFile;
use App\Backup\ArchiveWriter;
use App\Models\Connection;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Archives;

test('writes the compressed snapshot to its final path and leaves nothing else behind', function () {
    Storage::fake('backups');
    $file = Archives::fileFor(Connection::factory()->create());

    app(ArchiveWriter::class)->write($file);

    expect(Storage::disk('backups')->get($file->path))->toBe($file->contents)
        ->and(Storage::disk('backups')->allFiles())->toBe([$file->path]);
});

test('discards a file whose stored bytes do not match the expected checksum or size', function (string $mismatch) {
    Storage::fake('backups');
    $file = Archives::fileFor(Connection::factory()->create());
    $tampered = new ArchiveFile(
        path: $file->path,
        temporaryPath: $file->temporaryPath,
        contents: $file->contents,
        checksum: $mismatch === 'checksum' ? str_repeat('0', 64) : $file->checksum,
        sizeBytes: $mismatch === 'size' ? $file->sizeBytes + 1 : $file->sizeBytes,
    );

    expect(fn () => app(ArchiveWriter::class)->write($tampered))
        ->toThrow(ArchiveException::class, 'does not match what was written');

    expect(Storage::disk('backups')->allFiles())->toBe([]);
})->with([
    'a different checksum' => 'checksum',
    'a different size' => 'size',
]);

test('never overwrites an archive that already exists at the path', function () {
    Storage::fake('backups');
    $file = Archives::fileFor(Connection::factory()->create());
    Storage::disk('backups')->put($file->path, 'the only copy of this version');

    expect(fn () => app(ArchiveWriter::class)->write($file))
        ->toThrow(ArchiveException::class, 'never overwritten');

    expect(Storage::disk('backups')->get($file->path))->toBe('the only copy of this version')
        ->and(Storage::disk('backups')->allFiles())->toBe([$file->path]);
});

test('leaves the final path empty when the temporary file cannot be written', function () {
    Storage::fake('backups');
    $file = Archives::fileFor(Connection::factory()->create());
    $blocker = dirname($file->temporaryPath);
    Storage::disk('backups')->put($blocker, 'a file where the temporary directory belongs');

    expect(fn () => app(ArchiveWriter::class)->write($file))
        ->toThrow(ArchiveException::class, 'could not be written');

    expect(Storage::disk('backups')->exists($file->path))->toBeFalse()
        ->and(Storage::disk('backups')->allFiles())->toBe([$blocker]);
});

test('removes the temporary file when the snapshot cannot be moved into place', function () {
    Storage::fake('backups');
    $file = Archives::fileFor(Connection::factory()->create());
    $blocker = dirname($file->path, 2);
    Storage::disk('backups')->put($blocker, 'a file where the year directory belongs');

    expect(fn () => app(ArchiveWriter::class)->write($file))
        ->toThrow(ArchiveException::class, 'could not be moved into place');

    expect(Storage::disk('backups')->exists($file->path))->toBeFalse()
        ->and(Storage::disk('backups')->allFiles())->toBe([$blocker]);
});
