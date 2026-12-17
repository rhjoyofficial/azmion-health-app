<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Notify\Models\MessageLog;

/*
 * The Bytea cast (Core). PDO hands a bytea column to PHP as a stream resource, and Eloquent does not cache a
 * cast that returns a string, so the cast reads the same stream each time the attribute is read.
 */

it('reads a bytea attribute loaded from the database the same way every time', function (): void {
    $hash = BlindIndex::of(BlindIndex::PHONE, '+8801711000123');
    $created = MessageLog::factory()->to('+8801711000123')->create();

    $log = MessageLog::query()->exactly($created->id, $created->created_at->format('Y-m-d H:i:s.uP'))->firstOrFail();

    expect($log->to_hash)->toBe($hash)
        ->and($log->to_hash)->toBe($hash)
        ->and($log->toArray()['to_hash'])->toBe($hash);
});

it('decodes the same stream twice to the same bytes', function (): void {
    $stream = fopen('php://memory', 'r+b');
    fwrite($stream, "\x00\x01\xfe\xff");
    rewind($stream);

    expect(Bytea::bytes($stream))->toBe("\x00\x01\xfe\xff")
        ->and(Bytea::bytes($stream))->toBe("\x00\x01\xfe\xff");
});

it('decodes the hex text form and passes null through', function (): void {
    expect(Bytea::bytes('\x00ff'))->toBe("\x00\xff")
        ->and(Bytea::bytes(null))->toBeNull()
        ->and(Bytea::literal("\x00\xff"))->toBe('\x00ff');
});
