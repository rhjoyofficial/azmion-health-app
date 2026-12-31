<?php

declare(strict_types=1);

use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Support\PaymentProblem;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PerkFixtures as Perks;

uses(RefreshDatabase::class);

/*
 * Nobody finds a code by trying (plan-WP-14 decision 8): wrong, ended and switched off give one answer, only these count as tries, ten of
 * them in ten minutes, and whoever is over it still pays without a code. And the switches of the office.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00'));
    Perks::coupon();
    $this->try = function (string $code): string {
        try {
            Perks::quote($this->user->id, $this->person->id, code: $code);
        } catch (PaymentProblem $e) {
            return $e->problem;
        }

        return 'ok';
    };
});

it('gives one answer for a code that is not there, not yet there, ended or off', function (): void {
    Perks::coupon(['code' => 'SWITCHEDOFF', 'is_active' => false]);
    Perks::coupon(['code' => 'ISOVER', 'valid_to' => '2026-06-01 00:00:00+00']);
    Perks::coupon(['code' => 'NOTYET', 'valid_from' => '2039-01-01 00:00:00+00']);

    expect(array_map($this->try, ['NOTHERE1', 'SWITCHEDOFF', 'ISOVER', 'NOTYET', str_repeat('A', 500), "A\0B", "\xff\xfe"]))->each->toBe('coupon_wrong');
});

it('stops after ten wrong codes, also for a right one, and lets the patient pay without', function (): void {
    for ($i = 0; $i < 10; $i++) {
        expect(($this->try)("WRONG{$i}"))->toBe('coupon_wrong');
    }
    expect(($this->try)('WELCOME50'))->toBe('too_many_codes')->and(Perks::start($this->user, $this->booking->id, 500)->paymentId)->not->toBeNull();
    $this->clock->advance('11 minutes');
    expect(($this->try)('WELCOME50'))->toBe('ok');
});

it('counts a try before it looks: of two at the same moment after nine wrong ones only one is read', function (): void {
    for ($i = 0; $i < 9; $i++) {
        ($this->try)("WRONG{$i}");
    }
    $second = null;
    // While the tenth is looked for, somebody tries once more.
    DB::listen(function (QueryExecuted $query) use (&$second): void {
        if ($second === null && str_contains($query->sql, 'from "coupons"')) {
            $second = '';
            $second = ($this->try)('WELCOME50');
        }
    });

    expect(($this->try)('WRONG9'))->toBe('coupon_wrong')->and($second)->toBe('too_many_codes');
});

it('does not count a right code as a try', function (): void {
    for ($i = 0; $i < 15; $i++) {
        expect(($this->try)(' welcome 50 '))->toBe('ok');
    }
});

it('takes no new code while codes are paused, and keeps what is at the bank already', function (): void {
    $started = Perks::start($this->user, $this->booking->id, 450, 'WELCOME50');
    Pay::set('coupons.enabled', false);
    expect(($this->try)('WELCOME50'))->toBe('coupons_paused');
    Pay::press((string) $started->paymentId);
    expect(Pay::check((string) $started->paymentId)->status)->toBe('paid')->and(Checkout::query()->sole()->coupon_discount_taka)->toBe(50);
});
