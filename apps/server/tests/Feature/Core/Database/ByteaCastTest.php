<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Notify\Models\MessageLog;
use App\Models\User;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Support\ReceivedInvitations;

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

/*
 * One raw value in 65,536 begins with the two bytes that also start the hex text form. PDO hands over raw bytes, so
 * what follows them is not hex and must not be read as hex: such a phone number gave its owner a 500 on every request.
 */
dataset('raw bytes that look like the hex text form', [
    'followed by bytes that are no hex' => ['\x'.str_repeat("\xfe", 30)],
    'followed by letters that are all hex' => ['\x'.str_repeat('ab', 15)],
]);

it('gives the bytes of a stream as they are, also when they begin like the hex text form', function (string $raw): void {
    $stream = fopen('php://memory', 'r+b');
    fwrite($stream, $raw);

    expect(bin2hex((string) Bytea::bytes($stream)))->toBe(bin2hex($raw));
})->with('raw bytes that look like the hex text form');

it('finds the invitation of a person whose number has such a hash', function (string $raw): void {
    $user = User::factory()->withPhone()->create();
    $user->forceFill(['phone_hash' => $raw]);
    // Set and not saved yet: read back from the hex text form.
    expect(bin2hex((string) $user->phone_hash))->toBe(bin2hex($raw));
    $user->save();
    $invitation = AccountInvitation::factory()->create(['phone_hash' => $raw]);
    expect(bin2hex($invitation->phone_hash))->toBe(bin2hex($raw));

    $user = User::query()->findOrFail($user->id);

    expect(bin2hex((string) $user->phone_hash))->toBe(bin2hex($raw))
        ->and(bin2hex(AccountInvitation::query()->findOrFail($invitation->id)->phone_hash))->toBe(bin2hex($raw))
        ->and(app(ReceivedInvitations::class)->kindOf($user, $invitation->id))->toBe('family_adult');
})->with('raw bytes that look like the hex text form');

it('leaves a string alone that is not the hex text form to its end', function (string $value): void {
    expect(bin2hex((string) Bytea::bytes($value)))->toBe(bin2hex($value));
})->with([
    'no hex' => ['\xzz'],
    'an odd number of digits' => ['\x00f'],
    'hex with a line end' => ["\\x00ff\n"],
]);
