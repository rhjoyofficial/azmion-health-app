<?php

declare(strict_types=1);

use App\Modules\Foundation\Support\PinHasher;
use Illuminate\Support\Str;

/*
 * plan-WP-07 decision 11: argon2id over HMAC-SHA256(user id | PIN, PIN_PEPPER_KEY). The pepper and the user id are
 * part of what is hashed, so the hash proves nothing for another user, another pepper or the bare PIN.
 */

beforeEach(function (): void {
    $this->hasher = new PinHasher;
    $this->userId = (string) Str::uuid7();
});

it('makes an argon2id hash with the configured cost and checks the same PIN for the same user', function (): void {
    $hash = $this->hasher->make($this->userId, '246810');
    $info = password_get_info($hash);

    expect($hash)->toStartWith('$argon2id$')
        ->and($info['options']['memory_cost'])->toBe(config()->integer('hashing.argon.memory'))
        ->and($info['options']['time_cost'])->toBe(config()->integer('hashing.argon.time'))
        ->and($this->hasher->check($this->userId, '246810', $hash))->toBeTrue();
});

it('refuses a wrong PIN, another user and the bare PIN without the pepper', function (): void {
    $hash = $this->hasher->make($this->userId, '246810');

    expect($this->hasher->check($this->userId, '246811', $hash))->toBeFalse()
        ->and($this->hasher->check((string) Str::uuid7(), '246810', $hash))->toBeFalse()
        ->and(password_verify('246810', $hash))->toBeFalse()
        ->and(password_verify($this->userId.'|246810', $hash))->toBeFalse();
});

it('refuses every PIN once the pepper changes (rotation means a PIN reset by phone code)', function (): void {
    $hash = $this->hasher->make($this->userId, '246810');
    config(['hashing.pin_pepper_key' => str_repeat('b', 64)]);

    expect($this->hasher->check($this->userId, '246810', $hash))->toBeFalse();
});

it('answers false, never an error, for a missing hash or a hash of another algorithm', function (): void {
    expect($this->hasher->check($this->userId, '246810', null))->toBeFalse()
        ->and($this->hasher->check($this->userId, '246810', ''))->toBeFalse()
        ->and($this->hasher->check($this->userId, '246810', password_hash('246810', PASSWORD_BCRYPT)))->toBeFalse();
});

it('refuses to hash without a pepper of at least 32 characters (fail closed)', function (?string $pepper): void {
    config(['hashing.pin_pepper_key' => $pepper]);

    expect(fn () => $this->hasher->make($this->userId, '246810'))->toThrow(RuntimeException::class, 'PIN_PEPPER_KEY');
})->with([null, '', 'too-short-pepper']);
