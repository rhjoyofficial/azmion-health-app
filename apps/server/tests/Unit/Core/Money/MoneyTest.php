<?php

declare(strict_types=1);

use App\Core\Money\Money;
use App\Core\Money\MoneyException;
use App\Core\Money\MoneySplit;

/** Half up of taka * bp / 10000 in arbitrary precision: an independent reference for the integer code. */
function halfUpReference(int $taka, int $basisPoints): string
{
    return bcdiv(bcadd(bcmul((string) $taka, (string) $basisPoints), '5000'), '10000', 0);
}

describe('building an amount', function (): void {
    it('holds whole taka', function (): void {
        expect(Money::of(1250)->taka)->toBe(1250)
            ->and(Money::zero()->taka)->toBe(0)
            ->and(Money::of(PHP_INT_MAX)->taka)->toBe(PHP_INT_MAX);
    });

    it('refuses a negative amount', function (): void {
        Money::of(-1);
    })->throws(MoneyException::class, 'must not be below zero, got -1');

    it('sums a list, and an empty list is zero', function (): void {
        expect(Money::sum(Money::of(100), Money::of(250), Money::of(0))->taka)->toBe(350)
            ->and(Money::sum()->taka)->toBe(0);
    });
});

describe('adding and subtracting', function (): void {
    it('adds without changing either side', function (): void {
        $a = Money::of(499);
        $b = Money::of(1);

        expect($a->add($b)->taka)->toBe(500)
            ->and($a->taka)->toBe(499)
            ->and($b->taka)->toBe(1);
    });

    it('adds up to the bigint limit exactly', function (): void {
        expect(Money::of(PHP_INT_MAX - 1)->add(Money::of(1))->taka)->toBe(PHP_INT_MAX);
    });

    it('refuses an addition past the bigint limit', function (): void {
        Money::of(PHP_INT_MAX)->add(Money::of(1));
    })->throws(MoneyException::class, 'does not fit in a bigint');

    it('refuses a sum past the bigint limit', function (): void {
        Money::sum(Money::of(PHP_INT_MAX), Money::of(PHP_INT_MAX));
    })->throws(MoneyException::class, 'does not fit in a bigint');

    it('subtracts down to zero', function (): void {
        expect(Money::of(500)->subtract(Money::of(120))->taka)->toBe(380)
            ->and(Money::of(500)->subtract(Money::of(500))->isZero())->toBeTrue();
    });

    it('refuses a subtraction that would go below zero', function (): void {
        Money::of(100)->subtract(Money::of(101));
    })->throws(MoneyException::class, 'got -1');

    it('gives a signed difference when a balance may go below zero', function (): void {
        expect(Money::of(100)->difference(Money::of(101)))->toBe(-1)
            ->and(Money::of(101)->difference(Money::of(100)))->toBe(1)
            ->and(Money::zero()->difference(Money::of(PHP_INT_MAX)))->toBe(-PHP_INT_MAX)
            ->and(Money::of(PHP_INT_MAX)->difference(Money::zero()))->toBe(PHP_INT_MAX);
    });

    it('compares amounts', function (): void {
        expect(Money::of(5)->equals(Money::of(5)))->toBeTrue()
            ->and(Money::of(5)->equals(Money::of(6)))->toBeFalse()
            ->and(Money::of(6)->greaterThan(Money::of(5)))->toBeTrue()
            ->and(Money::of(5)->greaterThan(Money::of(5)))->toBeFalse()
            ->and(Money::of(5)->lessThan(Money::of(6)))->toBeTrue()
            ->and(Money::of(5)->lessThan(Money::of(5)))->toBeFalse();
    });
});

describe('one rounding rule: half up to whole taka (FR-PAY-08)', function (): void {
    it('rounds taka x basis points / 10000 half up', function (int $taka, int $basisPoints, int $expected): void {
        expect(Money::of($taka)->timesBasisPoints($basisPoints)->taka)->toBe($expected);
    })->with([
        'requirement example: 7.5% of 499 = 37.425' => [499, 750, 37],
        'exactly .5 goes up (0.5)' => [1, 5000, 1],
        'exactly .5 goes up (1.5)' => [3, 5000, 2],
        'exactly .5 goes up, not to even (2.5)' => [25, 1000, 3],
        'exactly .5 goes up (37.5)' => [500, 750, 38],
        'just below .5 goes down (0.4999)' => [1, 4999, 0],
        'just above .5 goes up (0.5001)' => [1, 5001, 1],
        'below .5 goes down (12.25)' => [245, 500, 12],
        'above .5 goes up (12.75)' => [255, 500, 13],
        'no fraction stays (125)' => [1250, 1000, 125],
        '0 bp is nothing' => [999_999, 0, 0],
        '10000 bp is the whole amount' => [999_999, 10_000, 999_999],
        'zero amount at any rate' => [0, 7_777, 0],
        '1 bp of 4999 (0.4999)' => [4_999, 1, 0],
        '1 bp of 5000 (0.5)' => [5_000, 1, 1],
        'above 100%: 150% of 3 (4.5)' => [3, 15_000, 5],
        'largest amount at 100%' => [PHP_INT_MAX, 10_000, PHP_INT_MAX],
        'largest amount at 50% (.5 goes up)' => [PHP_INT_MAX, 5_000, 4_611_686_018_427_387_904],
        'largest amount at 1 bp' => [PHP_INT_MAX, 1, 922_337_203_685_478],
        'large amount at 7.5%' => [123_456_789_012_345, 750, 9_259_259_175_926],
    ]);

    it('matches an arbitrary-precision reference for many amounts and rates', function (): void {
        mt_srand(20_270_115);
        for ($i = 0; $i < 5_000; $i++) {
            $taka = match ($i % 3) {
                0 => mt_rand(0, 100_000),
                1 => mt_rand(0, 1_000_000_000_000),
                default => mt_rand(0, PHP_INT_MAX),
            };
            $basisPoints = mt_rand(0, 10_000);

            expect((string) Money::of($taka)->timesBasisPoints($basisPoints)->taka)
                ->toBe(halfUpReference($taka, $basisPoints), "taka {$taka} at {$basisPoints} bp");
        }
    });

    it('refuses a negative rate', function (): void {
        Money::of(100)->timesBasisPoints(-1);
    })->throws(MoneyException::class, 'must not be below zero');

    it('refuses a result past the bigint limit', function (): void {
        Money::of(PHP_INT_MAX)->timesBasisPoints(10_001);
    })->throws(MoneyException::class, 'does not fit in a bigint');

    it('refuses a rate so large the rounding step itself would overflow', function (): void {
        Money::of(1)->timesBasisPoints(PHP_INT_MAX);
    })->throws(MoneyException::class, 'does not fit in a bigint');

    it('refuses when only the rounded part pushes past the limit', function (): void {
        // 200% of (MAX / 2 + 1): the whole-ten-thousands part still fits, the last 15,808 taka do not.
        Money::of(intdiv(PHP_INT_MAX, 2) + 1)->timesBasisPoints(20_000);
    })->throws(MoneyException::class, 'does not fit in a bigint');
});

describe('split(total, feeBp)', function (): void {
    it('gives the requirement example: 7.5% of 499 is 37, the rest 462', function (): void {
        $split = Money::of(499)->split(750);

        expect($split->fee->taka)->toBe(37)
            ->and($split->rest->taka)->toBe(462)
            ->and($split->total()->taka)->toBe(499);
    });

    it('handles the edges of the rate', function (): void {
        expect(Money::of(1000)->split(0)->fee->taka)->toBe(0)
            ->and(Money::of(1000)->split(0)->rest->taka)->toBe(1000)
            ->and(Money::of(1000)->split(10_000)->fee->taka)->toBe(1000)
            ->and(Money::of(1000)->split(10_000)->rest->taka)->toBe(0)
            ->and(Money::zero()->split(750)->total()->isZero())->toBeTrue()
            ->and(Money::of(1)->split(5_000)->fee->taka)->toBe(1)
            ->and(Money::of(1)->split(5_000)->rest->taka)->toBe(0);
    });

    it('always adds back to the total, for many totals and rates', function (): void {
        mt_srand(499_750);
        for ($i = 0; $i < 5_000; $i++) {
            $total = $i % 2 === 0 ? mt_rand(0, 1_000_000) : mt_rand(0, PHP_INT_MAX);
            $feeBasisPoints = mt_rand(0, 10_000);

            $split = Money::of($total)->split($feeBasisPoints);

            expect($split->fee->taka + $split->rest->taka)->toBe($total, "total {$total} at {$feeBasisPoints} bp")
                ->and((string) $split->fee->taka)->toBe(halfUpReference($total, $feeBasisPoints));
        }
    });

    it('cannot be built from parts that do not add up: only from a total and its fee', function (): void {
        expect((new ReflectionMethod(MoneySplit::class, '__construct'))->isPrivate())->toBeTrue();

        $split = MoneySplit::of(Money::of(100), Money::of(30));
        expect($split->fee->taka)->toBe(30)
            ->and($split->rest->taka)->toBe(70)
            ->and($split->total()->taka)->toBe(100);
        expect(fn () => MoneySplit::of(Money::of(100), Money::of(101)))->toThrow(MoneyException::class);
    });

    it('refuses a fee rate above 100%', function (): void {
        Money::of(100)->split(10_001);
    })->throws(MoneyException::class, 'between 0 and 10000 basis points, got 10001');

    it('refuses a negative fee rate', function (): void {
        Money::of(100)->split(-1);
    })->throws(MoneyException::class, 'between 0 and 10000 basis points, got -1');
});
