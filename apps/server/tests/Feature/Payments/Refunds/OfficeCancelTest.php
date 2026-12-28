<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Booking\Actions\Booking\CancelBooking;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Booking\Support\CancelBy;
use App\Modules\Payments\Actions\Refunds\OpenRefund;
use App\Modules\Payments\Actions\Refunds\SettleBookingDebts;
use App\Modules\Payments\Contracts\BookingDebts;
use App\Modules\Payments\Events\RefundDecided;
use App\Modules\Payments\Events\RefundDone;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Support\ConsultMoneyReader;
use App\Modules\Payments\Support\ConsultRefund;
use App\Modules\Payments\Support\TwoPeople;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;

uses(RefreshDatabase::class);

/*
 * The office cancels and gives more than the rule (plan-WP-13 decisions 26 and 44): never for the own side, never in pieces past the sum
 * of one person, and always with somebody who can say no. The rule gives half here: it is ten hours before the consults.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    Event::fake([RefundDecided::class, RefundDone::class]);
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = CalendarFixtures::doctor();
    [$this->ann, $this->ben] = [OfficeFixtures::office(['OPS', 'FIN'], 'Ann Office'), OfficeFixtures::office(['OPS', 'FIN'], 'Ben Office')];
    $this->paid = function (int $feeTaka, string $at): Booking {
        $booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, $at));
        DB::table('bookings')->where('id', $booking->id)->update(['fee_taka' => $feeTaka]);
        Pay::paid($this->user, $booking->id, shown: $feeTaka);

        return $booking;
    };
    $this->cancel = function (Booking $booking, bool $all = true, ?User $by = null, int $shown = 5000): void {
        app()->forgetScopedInstances();
        app(CancelBooking::class)->handle($booking->id, CancelBy::office($by ?? $this->ann, $all, $all ? null : $shown, 'The patient called.', MyBookingFixtures::version($booking->id)));
        app()->forgetScopedInstances();
    };
    $this->settle = fn (Booking $booking): bool => app(SettleBookingDebts::class)->handle($booking->id);
    $this->decide = fn (Booking $booking, bool $agrees, ?User $by = null) => app(SettleBookingDebts::class)->decide($booking->id, $by ?? $this->ben, $agrees);
    $this->late = fn () => $this->clock->set('2027-01-16 17:00:00');
});

afterEach(function (): void {
    Pay::commitChecks();
});

/** @param  Closure(): mixed  $do */
function pay13_bookingProblem(Closure $do): string
{
    try {
        $do();
    } catch (BookingProblem $e) {
        return $e->problem.': '.$e->words();
    }

    return 'nothing was refused';
}

describe('the own side', function (): void {
    it('is given what the rule gives, and no more', function (string $tie): void {
        $booking = ($this->paid)(500, '2027-01-17 09:00');
        ($this->late)();
        Pay::samePhone($this->ann, $tie === 'the payer' ? $this->user : BookingFixtures::caregiver($this->person, ['bookings']));

        expect(pay13_bookingProblem(fn () => ($this->cancel)($booking)))->toStartWith('own_money: ')->not->toContain('booking_errors.')
            ->and($booking->refresh()->status)->toBe('confirmed');
        ($this->cancel)($booking, all: false);
        expect(($this->settle)($booking))->toBeTrue()->and(Pay::refunds())->toBe([['office_cancel', 'approved', 250, 0, 250]]);
    })->with(['the payer', 'a caregiver']);

    it('gets everything when the rule gives everything', function (): void {
        $booking = ($this->paid)(500, '2027-01-17 09:00');
        Pay::samePhone($this->ann, $this->user);
        ($this->cancel)($booking);
        expect(($this->settle)($booking))->toBeTrue()->and(Pay::refunds())->toBe([['office_cancel', 'approved', 500, 0, 500]]);
    });

    it('is asked for the login that paid, also when that is not the patient', function (): void {
        $payer = BookingFixtures::caregiver($this->person, ['bookings', 'payments']);
        $booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-17 09:00'));
        Pay::paid($payer, $booking->id);
        ($this->late)();
        DB::table('caregiver_links')->where('caregiver_user_id', $payer->id)->update(['status' => 'revoked', 'revoked_at' => now(), 'ended_by' => $this->user->id]);
        Pay::samePhone($this->ann, $payer);
        expect(pay13_bookingProblem(fn () => ($this->cancel)($booking)))->toStartWith('own_money: ');
    });

    it('that began after the cancel gets the share of the rule, whatever the sum, and the log says why', function (int $feeTaka): void {
        $booking = ($this->paid)($feeTaka, '2027-01-17 09:00');
        ($this->late)();
        ($this->cancel)($booking);
        Pay::samePhone($this->ann, BookingFixtures::caregiver($this->person, ['bookings']));

        expect(($this->settle)($booking))->toBeTrue()->and(Pay::refunds())->toBe([['office_cancel', 'approved', intdiv($feeTaka, 2), 0, intdiv($feeTaka, 2)]])
            ->and((array) DB::table('audit_logs')->where('action', 'booking.refund_cut')->sole(['before', 'after', 'reason']))
            ->toMatchArray(['reason' => 'own_money'])
            ->and(json_decode((string) DB::table('audit_logs')->where('action', 'booking.refund_cut')->value('after'), true))->toBe(['refund_bp' => 5000]);
    })->with(['below the sum of one person' => 500, 'above it' => 5000]);
});

describe('the sum of one day', function (): void {
    it('counts office cancels above the rule: the second of 1,900 taka waits', function (): void {
        [$first, $second] = [($this->paid)(1900, '2027-01-17 09:00'), ($this->paid)(1900, '2027-01-17 09:30')];
        ($this->late)();
        ($this->cancel)($first);
        ($this->cancel)($second, by: $this->ben);

        expect(($this->settle)($first))->toBeTrue()->and(($this->settle)($second))->toBeFalse()
            ->and(array_column(Pay::refunds(), 1))->toBe(['approved', 'requested']);
    });

    it('counts them for a refund by hand', function (): void {
        $first = ($this->paid)(1900, '2027-01-17 09:00');
        ($this->late)();
        $people = app(TwoPeople::class);
        expect($people->needsSecond($this->user->id, 1900))->toBeFalse();
        ($this->cancel)($first);
        ($this->settle)($first);
        expect($people->needsSecond($this->user->id, 100))->toBeFalse()->and($people->needsSecond($this->user->id, 101))->toBeTrue()
            ->and($people->needsSecond($this->ben->id, 1900))->toBeFalse();
    });

    it('counts a refund by hand for them', function (): void {
        $booking = ($this->paid)(1900, '2027-01-17 09:00');
        ($this->late)();
        $basket = Checkout::factory()->paid()->create(['payer_user_id' => $this->user->id]);
        $payment = Payment::factory()->paid()->create(['checkout_id' => $basket->id, 'amount_taka' => $basket->total_taka]);
        Refund::factory()->create(['checkout_id' => $basket->id, 'payment_id' => $payment->id, 'amount_taka' => 101, 'cash_taka' => 101, 'reason_code' => 'complaint']);
        ($this->cancel)($booking);
        expect(($this->settle)($booking))->toBeFalse();
    });

    it('asks nobody when no money leaves, whatever the payer got before: an open due takes it all', function (int $left): void {
        $booking = ($this->paid)(5000, '2027-01-17 09:00')->refresh();
        ($this->late)();
        // Given by hand before: all but $left. Then the consult goes to a dearer doctor, and 100 taka are open.
        DB::transaction(function () use ($booking, $left): void {
            $money = app(ConsultMoneyReader::class)->lock(app(BookingDebts::class)->lock($booking->id));
            app(OpenRefund::class)->forConsult(new ConsultRefund($booking->id, 'refund_by_hand', $id = (string) Str::uuid7(), 'complaint', $id, 5000 - $left, 5000 - $left, 0,
                weAlone: true, bp: 10000, toCard: true, requestedBy: $this->ann->id, approvedBy: $this->ben->id, needsSecond: true), $money);
        });
        $due = Pay::pass($booking, feeTaka: 5100);
        ($this->cancel)($booking);
        $byHand = ['complaint', 'approved', 5000 - $left, 0, 5000 - $left];

        expect(app(TwoPeople::class)->needsSecond($this->user->id, 1))->toBeTrue()
            ->and(($this->settle)($booking))->toBe($left === 0)
            ->and(Pay::refunds())->toBe($left === 0 ? [$byHand] : [$byHand, ['office_cancel', 'requested', $left, 0, 0]])
            ->and($due->refresh()->status)->toBe($left === 0 ? 'netted' : 'open')
            ->and($booking->refresh()->refund_settled_at === null)->toBe($left !== 0)
            ->and(app(TwoPeople::class)->needsSecond($this->user->id, 0))->toBeFalse();
    })->with(['nothing leaves' => 0, 'one taka leaves' => 1]);

    it('does not count what the rule gives, a no, or the day before', function (string $case): void {
        [$first, $second] = [($this->paid)($case === 'a no' ? 5000 : 1900, '2027-01-17 09:00'), ($this->paid)(1900, '2027-01-17 09:30')];
        ($this->late)();
        ($this->cancel)($first, all: $case !== 'as much as the rule');
        ($this->settle)($first);
        if ($case === 'a no') {
            ($this->decide)($first, false);
        }
        if ($case === 'the day before') {
            DB::table('refunds')->update(['created_at' => '2027-01-15 16:59:00+00']);
        }
        ($this->cancel)($second);
        expect(($this->settle)($second))->toBeTrue();
    })->with(['as much as the rule', 'a no', 'the day before']);
});

describe('a no', function (): void {
    beforeEach(function (): void {
        $this->booking = ($this->paid)(5000, '2027-01-17 09:00');
        ($this->late)();
        ($this->cancel)($this->booking);
        ($this->settle)($this->booking);
        expect(array_column(Pay::refunds(), 1))->toBe(['requested']);
        $this->ruled = [['office_cancel', 'rejected', 5000, 0, 0], ['office_cancel', 'approved', 2500, 0, 2500]];
    });

    it('is taken although whoever asked has come to the side of the patient: the patient does not wait for ever', function (): void {
        Pay::samePhone($this->ann, BookingFixtures::caregiver($this->person, ['bookings']));
        expect(Pay::problem(fn () => ($this->decide)($this->booking, true))->problem)->toBe('own_money');
        ($this->decide)($this->booking, false);
        expect(Pay::refunds())->toBe($this->ruled);
    });

    it('is not taken from whoever asked, nor from the side of the patient', function (): void {
        expect(Pay::problem(fn () => ($this->decide)($this->booking, false, $this->ann))->problem)->toBe('second_person_same')
            ->and(Pay::problem(fn () => ($this->decide)($this->booking, false, $this->user))->problem)->toBe('own_money');
    });

    it('is all that is left when nobody knows who asked', function (): void {
        DB::table('bookings')->where('id', $this->booking->id)->update(['cancelled_by' => null]);
        expect(Pay::problem(fn () => ($this->decide)($this->booking, true))->problem)->toBe('asker_may_not');
        ($this->decide)($this->booking, false);
        expect(Pay::refunds())->toBe($this->ruled);
    });
});

it('waits for a second person also when the login behind the cancel is not known, and only a no ends it', function (): void {
    $booking = ($this->paid)(5000, '2027-01-17 09:00');
    ($this->late)();
    ($this->cancel)($booking);
    DB::table('bookings')->where('id', $booking->id)->update(['cancelled_by' => null]);
    expect(($this->settle)($booking))->toBeFalse()->and(Refund::query()->sole()->requested_by)->toBeNull();
    ($this->decide)($booking, false);
    expect(array_column(Pay::refunds(), 1))->toBe(['rejected', 'approved']);
});
