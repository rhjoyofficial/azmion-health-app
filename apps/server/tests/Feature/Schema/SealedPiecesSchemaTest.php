<?php

declare(strict_types=1);

use App\Core\Files\FileStore;
use App\Core\Files\ObjectPath;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\SiteFixturesVideos as Videos;

/* The word "pieces" in files.encryption (plan-WP-16 decision 28), migration 2026_12_30_016005. */

function piecesMigration(): object
{
    return require database_path('migrations/2026_12_30_016005_let_files_be_sealed_in_pieces.php');
}

/** @param array<string, mixed> $values */
function piecesRow(array $values): bool
{
    return DB::table('files')->insert([
        'bucket' => 'recordings', 'object_key' => 'consults/test/'.bin2hex(random_bytes(8)), 'mime' => 'audio/ogg', 'size_bytes' => 10,
        'sha256' => DB::raw("decode('".str_repeat('ab', 32)."', 'hex')"), 'encryption' => 'pieces', 'wrapped_data_key' => 'a wrapped key', ...$values,
    ]);
}

afterEach(function (): void {
    Videos::removeObjects();
});

it('takes a sealed file with its key and refuses one without', function (): void {
    expect(piecesRow([]))->toBeTrue()
        ->and(fn () => DB::transaction(fn () => piecesRow(['wrapped_data_key' => null])))->toThrow(QueryException::class, 'files_wrapped_key_check')
        ->and(fn () => DB::transaction(fn () => piecesRow(['encryption' => 'bucket'])))->toThrow(QueryException::class, 'files_wrapped_key_check')
        ->and(fn () => DB::transaction(fn () => piecesRow(['encryption' => 'halves'])))->toThrow(QueryException::class, 'files_encryption_check');
});

it('goes back and forth with other files inside, and does not go back over a sealed one', function (): void {
    app(FileStore::class)->storeGenerated(ObjectPath::brand(), 'a logo', 'image/png');
    piecesMigration()->down();
    expect(fn () => DB::transaction(fn () => piecesRow([])))->toThrow(QueryException::class, 'files_');
    piecesMigration()->up();

    piecesRow([]);
    // The older code cannot open such a file: better no way back than files nobody can read.
    expect(fn () => DB::transaction(fn () => piecesMigration()->down()))->toThrow(QueryException::class)
        ->and(DB::table('files')->where('encryption', 'pieces')->count())->toBe(1);
});
