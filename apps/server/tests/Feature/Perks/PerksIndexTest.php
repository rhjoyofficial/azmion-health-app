<?php

declare(strict_types=1);

use App\Core\Http\ListQuery;
use App\Modules\Payments\Actions\Refunds\SettleBookingDebts;
use App\Modules\Payments\Support\DoctorSignal;
use App\Modules\Perks\Actions\RecountLoyalty;
use App\Modules\Perks\Jobs\CountPerksJob;
use App\Modules\Perks\Jobs\EndLotsJob;
use App\Modules\Perks\Jobs\RecountLoyaltyJob;
use App\Modules\Perks\Support\InviteCodes;
use App\Modules\Perks\Support\TokenHistory;
use App\Modules\Perks\Support\TokenPages;
use App\Modules\Perks\Support\TokenPurse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\IndexPlan;
use Tests\Support\MyBookingFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PerkFixtures as Perks;
use Tests\Support\RefundFixtures as Back;

uses(RefreshDatabase::class);

/*
 * Discounts read an index and never a whole table (plan-WP-14, "Indexes"). The questions are the ones the code really sends, caught on the
 * way to the database. The steps and the rules for earning are a few rows of the office, so they are not on the list.
 */

const PERK14_TABLES = ['coupons', 'coupon_redemptions', 'token_lots', 'token_holds', 'perk_returns', 'perk_credits', 'loyalty_status', 'bionic_links', 'invite_codes', 'invite_redemptions', 'journal_lines', 'checkouts', 'doctor_earnings'];

beforeEach(function (): void {
    Pay::boot();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00'));
    Perks::coupon();
    Perks::tokens($this->user->id, 6000);
    /** @return list<string> the questions to our tables that read a whole one */
    $this->whole = function (Closure $do): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $do();
        DB::disableQueryLog();
        $tables = implode('|', PERK14_TABLES);
        $asked = array_filter(DB::getQueryLog(), static fn (array $one): bool => preg_match("/^\\s*select .*(from|join) \"?({$tables})\\b/is", $one['query']) === 1);
        expect($asked)->not->toBe([]);

        return array_values(array_filter(array_map(static fn (array $one): string => $one['query']."\n".IndexPlan::of($one['query'], $one['bindings']), $asked),
            static fn (string $plan): bool => preg_match("/Seq Scan on ({$tables})\\b/", $plan) === 1));
    };
});

it('for the price, the payment and the way back', function (): void {
    expect(($this->whole)(fn () => Perks::quote($this->user->id, $this->person->id, code: 'WELCOME50', tokenTaka: 40)))->toBe([])
        ->and(($this->whole)(fn () => Perks::paid($this->user, $this->booking->id, 410, 'WELCOME50', 40)))->toBe([])
        ->and(($this->whole)(function (): void {
            MyBookingFixtures::cancel($this->user, $this->booking->id, 10000, 'original_method');
            app()->forgetScopedInstances();
            app(SettleBookingDebts::class)->handle($this->booking->id);
        }))->toBe([]);
});

it('for the list of the office, and for the signal at a withdrawal', function (): void {
    Perks::paid($this->user, $this->booking->id, 410, 'WELCOME50', 40);
    Back::signIn(OfficeFixtures::office(['FIN'], 'Ann Office'));

    foreach (['coupons', 'tokens'] as $page) {
        expect(($this->whole)(fn () => OfficeFixtures::visit("/admin/perks/{$page}")->assertOk()))->toBe([], $page);
    }
    expect(($this->whole)(fn () => app(DoctorSignal::class)->of([$this->booking->doctor_id])))->toBe([]);
});

it('for what the app shows, for the step and for the end of tokens', function (): void {
    Perks::paid($this->user, $this->booking->id, 410, 'WELCOME50', 40);
    InviteCodes::of($this->user->id);

    expect(($this->whole)(function (): void {
        app(TokenPages::class)->tokens($this->user->id);
        app(TokenPages::class)->steps($this->user->id);
        app(TokenPages::class)->invites($this->user->id);
        app(TokenHistory::class)->of($this->user->id, ListQuery::from(new Request));
    }))->toBe([])
        ->and(($this->whole)(fn () => app(RecountLoyalty::class)->handle($this->user->id)))->toBe([])
        ->and(($this->whole)(fn () => app(TokenPurse::class)->end($this->user->id)))->toBe([]);
});

it('for the runs of the night and the hour', function (): void {
    foreach ([new EndLotsJob, new CountPerksJob, new RecountLoyaltyJob] as $job) {
        expect(($this->whole)(fn () => app()->call([$job, 'handle'])))->toBe([], $job::class);
    }
});
