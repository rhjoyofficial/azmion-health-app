<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

/*
 * The disk `local` is the workshop of the server. Files of people go out through FileStore, which asks who is there and whether the scanner
 * was; the framework would open an address of its own here, for reading and for writing, that knows neither.
 */

it('has no address, for reading or for writing', function (): void {
    expect(Route::has('storage.local'))->toBeFalse()->and(Route::has('storage.local.upload'))->toBeFalse()
        ->and(config('filesystems.disks.local.serve'))->toBeFalse();
});

it('gives no address away either', function (): void {
    Storage::disk('local')->temporaryUrl('a.txt', now()->addMinute());
})->throws(RuntimeException::class);
