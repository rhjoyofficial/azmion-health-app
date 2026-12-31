<?php

declare(strict_types=1);

use App\Modules\Payments\Contracts\Discount;
use App\Modules\Payments\Contracts\PurposeFacts;
use App\Modules\Payments\Support\DueLine;
use App\Modules\Payments\Support\PriceLines;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PerkFixtures as Perks;

uses(RefreshDatabase::class);

/*
 * What a consult costs less (plan-WP-14 decision 1): step, coupon on the list price, tokens on what is left, then the wallet, then the bank.
 * Nothing is written by asking.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    /** @return array{0: int, 1: int, 2: int, 3: int} shop, loyalty, coupon, tokens in taka */
    $this->cut = function (?string $code = null, int $tokenTaka = 0, int $list = 500, string $purpose = 'booking', ?string $doctor = null): array {
        $cut = Perks::quote($this->user->id, $this->person->id, $doctor, $list, $code, $tokenTaka, $purpose);

        return [$cut->perkTaka, $cut->loyaltyTaka, $cut->couponTaka, $cut->tokenTaka];
    };
});

describe('steps', function (): void {
    it('nobody without a step pays less', function (): void {
        expect(($this->cut)())->toBe([0, 0, 0, 0]);
    });

    it('takes the better of the shop and the loyalty step, or both when the setting says so', function (int $shop, int $loyalty, bool $both, array $cut): void {
        Perks::shop($this->user, $shop, ['max_discount_taka' => null]);
        Perks::loyalty($this->user->id, $loyalty, ['max_discount_taka' => null]);
        Pay::set('loyalty.stack_with_perk', $both);

        expect(($this->cut)())->toBe($cut);
    })->with([
        'the shop is better' => [1000, 300, false, [50, 0, 0, 0]],
        'loyalty is better' => [300, 1000, false, [0, 50, 0, 0]],
        'the same' => [500, 500, false, [25, 0, 0, 0]],
        'both' => [1000, 300, true, [50, 15, 0, 0]],
        'both, never above the price' => [8000, 5000, true, [400, 100, 0, 0]],
    ]);

    it('rounds half up and stops at the largest sum of the step', function (int $bp, ?int $most, int $list, int $taka): void {
        Perks::loyalty($this->user->id, $bp, ['max_discount_taka' => $most]);

        expect(($this->cut)(list: $list))->toBe([0, $taka, 0, 0]);
    })->with([[300, null, 350, 11], [300, null, 340, 10], [1000, 40, 500, 40]]);

    it('counts only while it is on, for this purpose, and with its switch', function (Closure $end): void {
        $end($this);

        expect(($this->cut)())->toBe([0, 0, 0, 0]);
    })->with([
        'loyalty is switched off' => [function (object $test): void {
            Perks::loyalty($test->user->id);
            Pay::set('loyalty.enabled', false);
        }],
        'the shop is switched off' => [function (object $test): void {
            Perks::shop($test->user);
            Pay::set('perks.enabled', false);
        }],
        'the step is for a chat' => [fn (object $test) => Perks::loyalty($test->user->id, with: ['applies_to' => ['doctor_chat']])],
        'the step is off' => [fn (object $test) => DB::table('loyalty_tiers')->where('id', Perks::loyalty($test->user->id)->id)->update(['is_active' => false])],
        'the step is over' => [fn (object $test) => Perks::loyalty($test->user->id, with: ['valid_to' => '2027-01-15 05:59:00+00'])],
        'the shop has said nothing for 30 days' => [fn (object $test) => Perks::shop($test->user, importedAt: '2026-12-16 06:00:00+00')],
        'the link has ended' => [function (object $test): void {
            Perks::shop($test->user);
            DB::table('bionic_links')->update(['unlinked_at' => DB::raw('linked_at')]);
        }],
    ]);
});

describe('a code', function (): void {
    it('gives its sum, or its part of the list price, but never more than is left', function (array $coupon, int $loyaltyBp, int $list, int $taka): void {
        Perks::coupon($coupon);
        if ($loyaltyBp > 0) {
            Perks::loyalty($this->user->id, $loyaltyBp, ['max_discount_taka' => null]);
        }

        expect(($this->cut)('WELCOME50', list: $list)[2])->toBe($taka);
    })->with([
        'a sum' => [[], 0, 500, 50],
        'a sum above what is left' => [['value_taka' => 450, 'max_uses' => 4], 2000, 500, 400],
        'nothing is left' => [[], 10000, 500, 0],
        'a part, of the list price' => [['kind' => 'percent', 'value_bp' => 1000, 'value_taka' => null, 'max_discount_taka' => 100], 2000, 500, 50],
        'a part, half up' => [['kind' => 'percent', 'value_bp' => 500, 'value_taka' => null, 'max_discount_taka' => 100], 0, 350, 18],
        'a part, at most' => [['kind' => 'percent', 'value_bp' => 5000, 'value_taka' => null, 'max_discount_taka' => 100], 0, 500, 100],
    ]);

    it('is read as people type it', function (string $typed): void {
        Perks::coupon();

        expect(($this->cut)($typed))->toBe([0, 0, 50, 0]);
    })->with(['WELCOME50', 'welcome50', ' Welcome 50 ']);

    it('says the same for a wrong one, one that is over, one that has not begun and one that is off', function (array $with, string $typed): void {
        Perks::coupon($with);

        $problem = Pay::problem(fn () => ($this->cut)($typed));
        expect([$problem->problem, $problem->status, $problem->field])->toBe(['coupon_wrong', 422, 'coupon']);
    })->with([
        'wrong' => [[], 'WELCOME51'], 'over' => [['valid_to' => '2027-01-15 05:59:59+00'], 'WELCOME50'], 'not begun' => [['valid_from' => '2027-01-15 06:00:01+00'], 'WELCOME50'],
        'off' => [['is_active' => false], 'WELCOME50'], 'far too long' => [[], str_repeat('W', 5000)], 'no text at all' => [[], "\xff\xfe"], 'a zero byte' => [[], "WEL\0COME"],
    ]);

    it('says why a real one cannot be used', function (array $with, int $list, string $purpose, string $code): void {
        Perks::coupon($with);

        expect(Pay::problem(fn () => ($this->cut)('WELCOME50', list: $list, purpose: $purpose))->problem)->toBe($code);
    })->with([
        'too little is bought' => [['min_spend_taka' => 501], 500, 'booking', 'coupon_min_spend'],
        'for another thing' => [[], 500, 'doctor_chat', 'coupon_not_for_this'],
    ]);

    it('is not read while codes are switched off', function (): void {
        Perks::coupon();
        Pay::set('coupons.enabled', false);

        expect(Pay::problem(fn () => ($this->cut)('WELCOME50'))->problem)->toBe('coupons_paused')->and(($this->cut)())->toBe([0, 0, 0, 0]);
    });

    it('counts wrong ones only: after ten nobody can try more for ten minutes, and everything else still works', function (): void {
        Perks::coupon();
        for ($try = 1; $try <= 12; $try++) {
            ($this->cut)('WELCOME50');
        }
        for ($try = 1; $try <= 10; $try++) {
            expect(Pay::problem(fn () => ($this->cut)('GUESS'.$try))->problem)->toBe('coupon_wrong');
        }

        $problem = Pay::problem(fn () => ($this->cut)('WELCOME50'));
        expect([$problem->problem, $problem->status])->toBe(['too_many_codes', 429])->and($problem->facts['retry_after_seconds'])->toBeGreaterThan(500)
            ->and(($this->cut)())->toBe([0, 0, 0, 0]);
        $this->clock->advance('601 seconds');
        expect(($this->cut)('WELCOME50'))->toBe([0, 0, 50, 0]);
    });
});

describe('tokens', function (): void {
    it('pay at most the wish, the part of the setting, and what the purse has, in whole taka', function (int $purse, int $wish, int $bp, int $taka, int $most): void {
        Perks::tokens($this->user->id, $purse);
        Pay::set('tokens.max_redeem_bp', $bp);
        $cut = Perks::quote($this->user->id, $this->person->id, tokenTaka: $wish);

        expect([$cut->tokenTaka, $cut->tokens(), $cut->mostTokenTaka])->toBe([$taka, $taka * 120, $most]);
    })->with([
        'the wish' => [60000, 20, 5000, 20, 250], 'the setting' => [60000, 999, 5000, 250, 250], 'the purse, the rest stays' => [250, 999, 5000, 2, 2],
        'less than one taka' => [119, 999, 5000, 0, 0], 'no tokens at all by the setting' => [60000, 999, 0, 0, 0], 'none wished' => [60000, 0, 5000, 0, 250],
    ]);

    it('take their part of what the step and the code leave, rounded down', function (): void {
        Perks::coupon();
        Perks::loyalty($this->user->id, 1980);
        Perks::tokens($this->user->id, 600000);

        expect(($this->cut)('WELCOME50', 999))->toBe([0, 99, 50, 175]);
    });

    it('that have ended do not count', function (): void {
        Perks::tokens($this->user->id, 1200, '2027-01-15 05:59:59+00');
        Perks::tokens($this->user->id, 240, '2027-01-15 06:00:01+00');

        expect(($this->cut)(tokenTaka: 999)[3])->toBe(2);
    });
});

describe('at oneself', function (): void {
    beforeEach(function (): void {
        Perks::coupon();
        Perks::tokens($this->user->id, 60000);
        Perks::loyalty($this->user->id);
        $this->doctor = CalendarFixtures::doctor();
        $this->doctorUser = DB::table('doctors')->where('id', $this->doctor)->value('user_id');
    });

    it('neither a code nor tokens; the step stays', function (): void {
        Perks::tokens($this->doctorUser, 60000);
        Perks::loyalty($this->doctorUser);

        expect(Pay::problem(fn () => Perks::quote($this->doctorUser, $this->person->id, $this->doctor, code: 'WELCOME50'))->problem)->toBe('coupon_not_for_this');
        $cut = Perks::quote($this->doctorUser, $this->person->id, $this->doctor, tokenTaka: 100);
        expect([$cut->loyaltyTaka, $cut->couponTaka, $cut->tokenTaka])->toBe([50, 0, 0]);
    });

    it('nor for a login with the same phone', function (): void {
        DB::update('UPDATE users SET (phone_enc, phone_hash) = (SELECT phone_enc, phone_hash FROM users WHERE id = ?) WHERE id = ?', [$this->user->id, $this->doctorUser]);

        expect(($this->cut)(tokenTaka: 100, doctor: $this->doctor))->toBe([0, 50, 0, 0]);
    });

    it('at any other doctor all of it', function (): void {
        expect(($this->cut)('WELCOME50', 100, doctor: $this->doctor))->toBe([0, 50, 50, 100]);
    });
});

it('leaves the bank its smallest sum: the wallet gives way first, then tokens, the code, the step', function (int $fee, int $wallet, array $cut, array $left): void {
    $facts = new PurposeFacts('p', true, null, $fee, 2000, 'd', false);
    $quote = (new PriceLines)->quote($facts, 'platform_collects', [], $wallet, 10, new Discount(loyaltyTaka: $cut[0], loyaltyTierId: 't', couponTaka: $cut[1], couponId: 'c', tokenTaka: $cut[2], tokensPerTaka: 120));

    expect([$quote->discount->loyaltyTaka, $quote->discount->couponTaka, $quote->discount->tokenTaka, $quote->walletTaka, $quote->toPayTaka()])->toBe($left);
})->with([
    'nothing gives way' => [500, 0, [50, 50, 20], [50, 50, 20, 0, 380]],
    'the wallet' => [500, 375, [50, 50, 20], [50, 50, 20, 370, 10]],
    'the wallet, then tokens' => [100, 3, [50, 30, 12], [50, 30, 10, 0, 10]],
    'tokens, then the code' => [100, 0, [50, 40, 5], [50, 40, 0, 0, 10]],
    'the code too' => [100, 0, [50, 43, 3], [50, 40, 0, 0, 10]],
    'and the step' => [100, 0, [95, 0, 0], [90, 0, 0, 0, 10]],
    'all of it is paid: the bank gets nothing' => [500, 0, [100, 200, 200], [100, 200, 200, 0, 0]],
]);

it('never discounts a due, and shows every discount as a line of its own', function (): void {
    $facts = new PurposeFacts('p', true, null, 100, 2000, 'd', false);
    $quote = (new PriceLines)->quote($facts, 'platform_collects', [new DueLine('due', 'owner', 'booking', 70)], 0, 10, new Discount(perkTaka: 40, perkTierId: 's', couponTaka: 60, couponId: 'c'));

    expect($quote->toPayTaka())->toBe(70)->and($quote->toArray()['lines'])->toBe([
        ['kind' => 'doctor_service', 'taka' => 100], ['kind' => 'perk_discount', 'taka' => -40], ['kind' => 'coupon_discount', 'taka' => -60], ['kind' => 'due', 'taka' => 70],
    ]);
});
