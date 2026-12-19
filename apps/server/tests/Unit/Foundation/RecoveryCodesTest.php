<?php

declare(strict_types=1);

use App\Core\Crypto\RecoveryCodeHash;
use App\Modules\Foundation\Support\RecoveryCodes;

/*
 * Recovery code format and storage (plan-WP-07 decision 14): 8 codes x 10 Crockford base32 characters grouped 5-5,
 * only keyed hashes stored, forgiving input, one use each.
 */

const RECOVERY_UNIT_USER = '019b1000-0000-7000-8000-0000000000aa';

it('makes 8 different codes of 10 Crockford base32 characters, grouped 5-5, without I, L, O or U', function (): void {
    $codes = RecoveryCodes::generate(RECOVERY_UNIT_USER)['plain'];

    expect($codes)->toHaveCount(8)->and(array_unique($codes))->toHaveCount(8);
    foreach ($codes as $code) {
        expect($code)->toMatch('/^[0-9A-HJKMNP-TV-Z]{5}-[0-9A-HJKMNP-TV-Z]{5}$/');
    }
});

it('stores only keyed hashes: no code, and nothing that matches without the key and the user id', function (): void {
    $made = RecoveryCodes::generate(RECOVERY_UNIT_USER);
    $plain = str_replace('-', '', $made['plain'][0]);

    expect($made['stored'])->not->toContain($plain)
        ->and(json_decode($made['stored'], true))->toContain(RecoveryCodeHash::of(RECOVERY_UNIT_USER, $plain))
        ->and(json_decode($made['stored'], true))->not->toContain(RecoveryCodeHash::of('019b1000-0000-7000-8000-0000000000bb', $plain))
        ->and(json_decode($made['stored'], true))->not->toContain(hash('sha256', $plain));
});

it('normalises typing the Crockford way: case, spaces and dashes ignored, I and L read as 1, O as 0', function (string $typed, ?string $expected): void {
    expect(RecoveryCodes::normalise($typed))->toBe($expected);
})->with([
    'grouped' => ['7K2QD-M9XRT', '7K2QDM9XRT'],
    'lower case with spaces' => ['7k2qd m9xrt', '7K2QDM9XRT'],
    'look-alikes' => ['IL0OD-M9XRT', '1100DM9XRT'],
    'U is not a digit' => ['7K2QU-M9XRT', null],
    'too short' => ['7K2QD-M9XR', null],
    'empty' => ['', null],
]);

it('consumes a code once and leaves the others', function (): void {
    $made = RecoveryCodes::generate(RECOVERY_UNIT_USER);

    $left = RecoveryCodes::consume($made['stored'], RECOVERY_UNIT_USER, strtolower($made['plain'][2]));

    expect($left)->not->toBeNull()
        ->and(RecoveryCodes::remaining($left))->toBe(7)
        ->and(RecoveryCodes::consume($left, RECOVERY_UNIT_USER, $made['plain'][2]))->toBeNull()
        ->and(RecoveryCodes::consume($left, RECOVERY_UNIT_USER, $made['plain'][5]))->not->toBeNull()
        ->and(RecoveryCodes::consume($made['stored'], '019b1000-0000-7000-8000-0000000000bb', $made['plain'][2]))->toBeNull()
        ->and(RecoveryCodes::consume(null, RECOVERY_UNIT_USER, $made['plain'][2]))->toBeNull();
});
