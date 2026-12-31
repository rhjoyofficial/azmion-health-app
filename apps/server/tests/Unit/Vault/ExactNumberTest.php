<?php

declare(strict_types=1);

use App\Modules\Vault\Support\ExactNumber;

/* plan-WP-18 decision 26: a number fits numeric(14,4) or is refused, and a limit is compared to the last digit. */

it('takes what the column can hold, and nothing else', function (string $text, bool $fits): void {
    expect(ExactNumber::of($text) !== null)->toBe($fits);
})->with([
    ['4', true], ['4.2', true], ['0.0001', true], ['-3.5', true], ['9999999999.9999', true],
    ['', false], ['4.', false], ['.5', false], ['4,2', false], ['4.20001', false], ['12345678901', false], ['1e3', false], ['৪', false], ["4\n", false], ['NaN', false], ['+4', false],
]);

it('counts the limit itself as inside', function (string $number, bool $outside): void {
    expect(ExactNumber::of($number)?->isOutside('2.5000', '6.5000'))->toBe($outside);
})->with([['2.5', false], ['2.4999', true], ['6.5000', false], ['6.5001', true], ['-7', true], ['10', true]]);

it('has no limit on a side that is not given', function (): void {
    expect(ExactNumber::of('-5')?->isOutside(null, '1'))->toBeFalse()
        ->and(ExactNumber::of('5')?->isOutside('1', null))->toBeFalse()
        ->and(ExactNumber::of('5')?->isOutside(null, null))->toBeFalse();
});
