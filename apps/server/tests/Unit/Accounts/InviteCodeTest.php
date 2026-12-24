<?php

declare(strict_types=1);

use App\Core\Crypto\InviteCodeMac;
use App\Core\Crypto\OtpMac;

/*
 * plan-WP-08 decision 14: the 6-digit code an inviter passes on by voice is stored as a keyed HMAC over (invitation
 * id, code), the OtpMac pattern, in `account_invitations.invite_code_hash` (bytea, 32 bytes). Only Core\Crypto
 * computes HMACs (architecture rule).
 */

const ICT_ID = '0195f3c2-0000-7000-8000-000000000001';

it('gives the same 32 raw bytes for the same invitation and code', function (): void {
    $a = InviteCodeMac::of(ICT_ID, '123456');

    expect($a)->toBe(InviteCodeMac::of(ICT_ID, '123456'))
        ->and(strlen($a))->toBe(32);
});

it('ties the code to its invitation, so the same code on two invitations gives two hashes', function (): void {
    expect(InviteCodeMac::of(ICT_ID, '123456'))
        ->not->toBe(InviteCodeMac::of('0195f3c2-0000-7000-8000-000000000002', '123456'))
        ->not->toBe(InviteCodeMac::of(ICT_ID, '123457'));
});

it('reads the id case-blind, so a stored lower-case id and an upper-case one match', function (): void {
    expect(InviteCodeMac::of(strtoupper(ICT_ID), '123456'))->toBe(InviteCodeMac::of(ICT_ID, '123456'));
});

it('mixes its own purpose in, so it never equals the sign-in code hash of the same id and code', function (): void {
    expect(bin2hex(InviteCodeMac::of(ICT_ID, '123456')))->not->toBe(OtpMac::of(ICT_ID, '123456'));
});

it('uses the blind index key, so a copy of the table cannot be matched against the million codes without it', function (): void {
    $before = InviteCodeMac::of(ICT_ID, '123456');
    config(['core.blind_index.key' => str_repeat('k', 32)]);

    expect(InviteCodeMac::of(ICT_ID, '123456'))->not->toBe($before)
        ->and(InviteCodeMac::of(ICT_ID, '123456'))->not->toBe(hash_hmac('sha256', '123456', (string) config('app.key'), true));
});

it('matches the right code in constant time and refuses a wrong one, a null hash or a code that is not six digits', function (): void {
    $stored = InviteCodeMac::of(ICT_ID, '123456');

    expect(InviteCodeMac::matches(ICT_ID, '123456', $stored))->toBeTrue()
        ->and(InviteCodeMac::matches(ICT_ID, '654321', $stored))->toBeFalse()
        ->and(InviteCodeMac::matches(ICT_ID, '123456', null))->toBeFalse()
        ->and(InviteCodeMac::matches(ICT_ID, '12345', $stored))->toBeFalse()
        ->and(InviteCodeMac::matches(ICT_ID, '12345a', $stored))->toBeFalse();
});

it('refuses to hash a code that is not six digits or an id that is not a uuid, and refuses a short key', function (): void {
    expect(fn () => InviteCodeMac::of(ICT_ID, '1234567'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => InviteCodeMac::of('invitation-1', '123456'))->toThrow(InvalidArgumentException::class);

    config(['core.blind_index.key' => 'short']);

    expect(fn () => InviteCodeMac::of(ICT_ID, '123456'))->toThrow(RuntimeException::class);
});

it('makes a new code of six digits, leading zeros kept', function (): void {
    $codes = array_map(fn (): string => InviteCodeMac::newCode(), range(1, 50));

    expect(array_filter($codes, fn (string $code): bool => preg_match('/\A\d{6}\z/', $code) !== 1))->toBe([]);
});
