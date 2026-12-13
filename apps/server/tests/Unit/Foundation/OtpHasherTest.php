<?php

declare(strict_types=1);

use App\Modules\Foundation\Support\OtpHasher;

// plan-WP-07 decision 5: a code is stored only as HMAC-SHA256 keyed by the blind index key (purpose `otp`) over
// (code row id, code), compared with hash_equals; a database copy cannot be matched against the 1,000,000 codes.

beforeEach(function (): void {
    $this->hasher = new OtpHasher;
    $this->id = '01937a1c-0000-7000-8000-000000000001';
});

it('hashes the code with the row id, the same way every time', function (): void {
    $hash = $this->hasher->hash($this->id, '123456');

    expect($hash)->toMatch('/^[0-9a-f]{64}$/')
        ->and($this->hasher->hash($this->id, '123456'))->toBe($hash)
        ->and($hash)->not->toBe(hash('sha256', '123456'))
        ->and($hash)->not->toBe(hash_hmac('sha256', '123456', (string) config('core.blind_index.key')));
});

it('gives another hash for another row id or another code', function (): void {
    $hash = $this->hasher->hash($this->id, '123456');

    expect($this->hasher->hash('01937a1c-0000-7000-8000-000000000002', '123456'))->not->toBe($hash)
        ->and($this->hasher->hash($this->id, '123457'))->not->toBe($hash);
});

it('checks a code against the stored hash', function (): void {
    $stored = $this->hasher->hash($this->id, '004321');

    expect($this->hasher->check($this->id, '004321', $stored))->toBeTrue()
        ->and($this->hasher->check($this->id, '004322', $stored))->toBeFalse()
        ->and($this->hasher->check('01937a1c-0000-7000-8000-000000000009', '004321', $stored))->toBeFalse()
        ->and($this->hasher->check($this->id, '004321', ''))->toBeFalse();
});

it('depends on the key: another key gives another hash, no key refuses', function (): void {
    $hash = $this->hasher->hash($this->id, '123456');

    config(['core.blind_index.key' => 'another-test-only-blind-index-key-0000']);
    expect($this->hasher->hash($this->id, '123456'))->not->toBe($hash);

    config(['core.blind_index.key' => '']);
    expect(fn () => $this->hasher->hash($this->id, '123456'))->toThrow(RuntimeException::class);
});

it('makes 6-digit codes, leading zeros kept', function (): void {
    $codes = [];
    for ($i = 0; $i < 200; $i++) {
        $codes[] = $this->hasher->generate();
    }

    expect($codes)->each->toMatch('/^\d{6}$/')
        ->and(count(array_unique($codes)))->toBeGreaterThan(150);
});
