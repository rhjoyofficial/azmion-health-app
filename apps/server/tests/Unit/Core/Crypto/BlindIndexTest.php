<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;

it('gives the same 32-byte hash for the same purpose and value', function (): void {
    $a = BlindIndex::of(BlindIndex::PHONE, '+8801711000000');
    $b = BlindIndex::of(BlindIndex::PHONE, '+8801711000000');

    expect($a)->toBe($b)->and(strlen($a))->toBe(32);
});

it('gives different hashes for different values', function (): void {
    expect(BlindIndex::of(BlindIndex::PHONE, '+8801711000000'))
        ->not->toBe(BlindIndex::of(BlindIndex::PHONE, '+8801711000001'));
});

it('mixes the purpose in, so a phone hash never equals a NID hash of the same text', function (): void {
    expect(BlindIndex::of(BlindIndex::PHONE, '8801711000000'))
        ->not->toBe(BlindIndex::of(BlindIndex::NID, '8801711000000'));
});

it('uses its own key, not the app key or the audit key', function (): void {
    $value = '+8801711000000';
    $withBlindKey = BlindIndex::of(BlindIndex::PHONE, $value);

    expect($withBlindKey)
        ->not->toBe(hash_hmac('sha256', BlindIndex::PHONE."\x1f".$value, (string) config('app.key'), true))
        ->not->toBe(hash_hmac('sha256', BlindIndex::PHONE."\x1f".$value, (string) config('core.audit.hmac_key'), true));

    config(['core.blind_index.key' => str_repeat('k', 32)]);

    expect(BlindIndex::of(BlindIndex::PHONE, $value))->not->toBe($withBlindKey);
});

it('refuses an unknown purpose, an empty value and a missing or short key', function (): void {
    expect(fn () => BlindIndex::of('email', 'a@b.c'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => BlindIndex::of(BlindIndex::PHONE, ''))->toThrow(InvalidArgumentException::class);

    config(['core.blind_index.key' => 'short']);
    expect(fn () => BlindIndex::of(BlindIndex::PHONE, '+8801711000000'))->toThrow(RuntimeException::class);

    config(['core.blind_index.key' => null]);
    expect(fn () => BlindIndex::of(BlindIndex::PHONE, '+8801711000000'))->toThrow(RuntimeException::class);
});
