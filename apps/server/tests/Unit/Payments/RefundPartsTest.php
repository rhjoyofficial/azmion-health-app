<?php

declare(strict_types=1);

use App\Modules\Payments\Support\PaidBasket;
use App\Modules\Payments\Support\RefundPart;
use App\Modules\Payments\Support\RefundParts;

/* The arithmetic of a refund (plan-WP-13 decisions 20 to 22), without a database. */

it('gives back so much that the consult costs the rest', function (int $price, int $bp, int $paid, int $owed, int $base, int $back): void {
    expect(RefundParts::ofRule($price, $bp, $paid, $owed))->toBe(['base' => $base, 'back' => $back]);
})->with([
    'half of 500' => [500, 5000, 500, 0, 250, 250],
    'all of it' => [500, 10000, 500, 0, 500, 500],
    'nothing' => [500, 0, 500, 0, 0, 0],
    'half up' => [333, 5000, 333, 0, 167, 167],
    'a due of 100 is a part of what goes back (P6c)' => [600, 5000, 500, 100, 300, 300],
    'something went back before: only the rest' => [500, 5000, 400, 0, 250, 150],
    'more went back before than the rule gives' => [500, 5000, 200, 0, 250, 0],
    'a due that is larger than what goes back' => [900, 2500, 500, 400, 225, 225],
]);

it('takes from the doctor what fits the running base, and three thirds make one whole', function (): void {
    expect(RefundParts::doctorPart(400, 250, 500, 0))->toBe(200)->and(RefundParts::doctorPart(480, 300, 600, 0))->toBe(240);
    $taken = 0;
    foreach ([167, 334, 500] as $base) {
        $taken += RefundParts::doctorPart(400, $base, 500, $taken);
    }
    expect($taken)->toBe(400)->and(RefundParts::doctorPart(400, 900, 500, 0))->toBe(400) // never more than the share
        ->and(RefundParts::doctorPart(400, 100, 500, 200))->toBe(0) // and nothing is given back to the doctor
        ->and(RefundParts::doctorPart(0, 0, 0, 0))->toBe(0);
});

it('goes through the baskets one after the other, the card part first', function (): void {
    $baskets = [new PaidBasket('one', 'payer', 500, 'card-1', 380), new PaidBasket('two', 'other', 100, null, 0), new PaidBasket('three', 'payer', 0, 'card-3', 0)];
    $rows = static fn (array $parts): array => array_map(static fn (RefundPart $part): array => [$part->checkoutId, $part->payerId, $part->paymentId, $part->amountTaka, $part->fromPaymentTaka, $part->cashTaka, $part->walletTaka()], $parts);

    expect($rows(RefundParts::overBaskets(300, true, $baskets)))->toBe([['one', 'payer', 'card-1', 300, 300, 300, 0]])
        ->and($rows(RefundParts::overBaskets(550, true, $baskets)))->toBe([['one', 'payer', 'card-1', 500, 380, 380, 120], ['two', 'other', null, 50, 0, 0, 50]])
        ->and($rows(RefundParts::overBaskets(450, false, $baskets)))->toBe([['one', 'payer', 'card-1', 450, 380, 0, 450]])
        ->and(RefundParts::overBaskets(0, true, $baskets))->toBe([])
        ->and(fn () => RefundParts::overBaskets(601, true, $baskets))->toThrow(LogicException::class, '1 taka have no payment to go back to');
});

it('rounds half up, and knows no negative share', function (): void {
    expect(RefundParts::share(5, 1, 2))->toBe(3)->and(RefundParts::share(500, 2000, 10000))->toBe(100)->and(RefundParts::share(1, 4999, 10000))->toBe(0)
        ->and(fn () => RefundParts::share(-1, 1, 2))->toThrow(InvalidArgumentException::class)->and(fn () => RefundParts::share(1, 1, 0))->toThrow(InvalidArgumentException::class);
});
