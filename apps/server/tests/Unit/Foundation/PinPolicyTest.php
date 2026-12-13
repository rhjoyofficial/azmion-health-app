<?php

declare(strict_types=1);

use App\Modules\Foundation\Support\PinPolicy;

/*
 * plan-WP-07 decision 10: a PIN is exactly 6 digits and not easy to guess (one digit repeated, an ascending or
 * descending run, or one of the 20 most common 6-digit PINs).
 */

it('accepts six digits that are not easy to guess', function (string $pin): void {
    expect(PinPolicy::problem($pin))->toBeNull()
        ->and(PinPolicy::accepts($pin))->toBeTrue();
})->with(['246810', '193857', '502913', '123457', '135790', '890123', '098765']);

it('refuses anything that is not exactly six Latin digits', function (string $pin): void {
    expect(PinPolicy::problem($pin))->toBe(PinPolicy::FORMAT)
        ->and(PinPolicy::accepts($pin))->toBeFalse();
})->with([
    'five digits' => '24681',
    'seven digits' => '2468101',
    'a letter' => '24681a',
    'Bangla digits (the form converts them first)' => '২৪৬৮১০',
    'a space' => ' 24681',
    'a trailing newline' => "246810\n",
    'empty' => '',
]);

it('refuses one digit repeated six times', function (string $pin): void {
    expect(PinPolicy::problem($pin))->toBe(PinPolicy::TOO_EASY);
})->with(array_map(fn (int $d): string => str_repeat((string) $d, 6), range(0, 9)));

it('refuses every ascending and descending run', function (string $pin): void {
    expect(PinPolicy::problem($pin))->toBe(PinPolicy::TOO_EASY);
})->with(['012345', '123456', '234567', '345678', '456789', '987654', '876543', '765432', '654321', '543210']);

it('refuses the 20 most common six-digit PINs', function (string $pin): void {
    expect(PinPolicy::problem($pin))->toBe(PinPolicy::TOO_EASY);
})->with(PinPolicy::COMMON);

it('keeps exactly 20 distinct six-digit entries in the common list', function (): void {
    expect(PinPolicy::COMMON)->toHaveCount(20)
        ->and(array_unique(PinPolicy::COMMON))->toHaveCount(20)
        ->and(array_filter(PinPolicy::COMMON, fn (string $pin): bool => preg_match('/^[0-9]{6}$/D', $pin) !== 1))->toBe([]);
});
