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
use App\Modules\Payments\Models\DoctorEarning;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Support\ConsultMoneyReader;
use App\Modules\Payments\Support\ConsultRefund;
use App\Modules\Payments\Support\Postings;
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
    $this->decide = fn (Booking $booking, bool $agrees, ?User $by = null) => app(SettleBookingDebts::class)->decide($booking->id, $by ?? $this->ben, $agrees, Pay::waitingRow($booking->id));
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

describe('a yes', function (): void {
    beforeEach(function (): void {
        // 2,500 were paid, then the consult went to a dearer doctor and 1,000 are open. The due is closed first, so the yes is asked for 2,500.
        $this->booking = ($this->paid)(2500, '2027-01-17 09:00')->refresh();
        $this->due = Pay::pass($this->booking, feeTaka: 3500);
        ($this->late)();
        ($this->cancel)($this->booking);
        expect(($this->settle)($this->booking))->toBeFalse()->and(Pay::refunds())->toBe([['office_cancel', 'requested', 2500, 0, 0]])
            ->and(Pay::balances())->toBe([1100 => 2500, 1200 => 1000, 2100 => 2800, 4110 => 700]);
        $this->asked = Refund::query()->sole()->id;
        /** The open due goes along with another booking of the same patient. */
        $this->payDue = function (User $payer): void {
            $other = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-18 09:00'));
            Pay::paid($payer, $other->id, shown: 1500);
            expect($this->due->refresh()->status)->toBe('paid')->and(Pay::balances())->toBe([1100 => 4000, 2100 => 3200, 4110 => 800]);
        };
        $this->answer = fn (bool $agrees, ?string $row = null) => app(SettleBookingDebts::class)->decide($this->booking->id, $this->ben, $agrees, $row ?? Pay::waitingRow($this->booking->id));
        $this->yes = fn (?string $row = null) => ($this->answer)(true, $row);
        /** @return array<string, int> what the doctor of now gave back, and of which base */
        $this->doctorGave = fn (): array => DoctorEarning::query()->where('booking_id', $this->booking->id)->whereNull('ended_at')->sole()->only(['clawed_back_taka', 'base_taka']);
        $this->isSettled = fn (): bool => $this->booking->refresh()->refund_settled_at !== null;
        $this->renewed = [['office_cancel', 'rejected', 2500, 0, 0], ['office_cancel', 'requested', 1000, 0, 0], ['office_cancel', 'requested', 2500, 0, 0]];
        $this->rows = fn (): array => collect(Pay::refunds())->sort()->values()->all();
    });

    it('pays what was asked for while nothing has changed', function (): void {
        ($this->yes)($this->asked);

        expect(Pay::refunds())->toBe([['office_cancel', 'approved', 2500, 0, 2500]])->and($this->due->refresh()->status)->toBe('netted')
            ->and(Pay::balances())->toBe([1100 => 2500, 2210 => 2500])->and(($this->doctorGave)())->toBe(['clawed_back_taka' => 2800, 'base_taka' => 3500])
            ->and(($this->isSettled)())->toBeTrue();
    });

    it('pays what was asked for also when the due was waived meanwhile: we bear it', function (): void {
        $entry = app(Postings::class)->dueWaived($this->due->id, $this->due->payer_user_id, 1000, $this->ann->id);
        $this->due->forceFill(['status' => 'waived', 'waived_by' => $this->ann->id, 'waive_reason' => 'Goodwill', 'settled_entry_id' => $entry])->save();
        ($this->yes)($this->asked);

        expect(Pay::refunds())->toBe([['office_cancel', 'approved', 2500, 0, 2500]])->and(($this->doctorGave)())->toBe(['clawed_back_taka' => 2800, 'base_taka' => 3500])
            ->and(Pay::balances())->toBe([1100 => 2500, 2210 => 2500, 4110 => 1000, 5120 => 1000])->and(($this->isSettled)())->toBeTrue();
    });

    it('does not count for more than was asked: the due was paid meanwhile, so it is asked again with the sum of now', function (bool $byAnother): void {
        ($this->payDue)($byAnother ? BookingFixtures::caregiver($this->person, ['bookings', 'payments']) : $this->user);
        $books = Pay::balances();
        $problem = Pay::problem(fn () => ($this->yes)());

        expect([$problem->problem, $problem->status, $problem->facts])->toBe(['refund_changed', 409, ['taka' => 3500]])
            ->and($problem->words())->toContain('3500')->not->toContain('{')->not->toContain('payment_errors.')
            ->and(($this->rows)())->toEqualCanonicalizing($this->renewed)->and(Pay::balances())->toBe($books)
            ->and(($this->doctorGave)())->toBe(['clawed_back_taka' => 0, 'base_taka' => 0])->and(($this->isSettled)())->toBeFalse()
            ->and(Refund::query()->where('status', 'requested')->get()->map->only(['requested_by', 'approved_by'])->unique()->all())->toBe([['requested_by' => $this->ann->id, 'approved_by' => null]]);
        // Nobody but the second person moves it on, and the next yes counts.
        expect(($this->settle)($this->booking))->toBeFalse()->and(($this->rows)())->toEqualCanonicalizing($this->renewed);
        ($this->yes)();

        expect(($this->rows)())->toEqualCanonicalizing([['office_cancel', 'rejected', 2500, 0, 0], ['office_cancel', 'approved', 1000, 0, 1000], ['office_cancel', 'approved', 2500, 0, 2500]])
            ->and(Pay::balances())->toBe([1100 => 4000, 2100 => 400, 2210 => 3500, 4110 => 100])->and(($this->doctorGave)())->toBe(['clawed_back_taka' => 2800, 'base_taka' => 3500])
            ->and(($this->isSettled)())->toBeTrue()->and(Pay::problem(fn () => ($this->yes)())->problem)->toBe('nothing_waits');
    })->with(['by the same login' => false, 'by another login of the family' => true]);

    it('to a row of before does not count for the new one, nor does a no: a second tap pays nothing and ends nothing', function (bool $agrees): void {
        ($this->payDue)($this->user);
        $books = Pay::balances();
        foreach (['the first tap' => true, 'the second' => $agrees] as $tap => $answer) {
            $problem = Pay::problem(fn () => ($this->answer)($answer, $this->asked));
            expect([$problem->problem, $problem->facts])->toBe(['refund_changed', ['taka' => 3500]], $tap);
        }
        expect(($this->rows)())->toEqualCanonicalizing($this->renewed)->and(Pay::balances())->toBe($books);

        ($this->yes)();
        expect(Pay::balances()[2210])->toBe(3500)->and(($this->isSettled)())->toBeTrue();
    })->with(['a second yes' => true, 'a no after it' => false]);

    it('is not needed for a no: the rule gives half of the new price', function (): void {
        ($this->payDue)($this->user);
        ($this->decide)($this->booking, false);

        expect(($this->rows)())->toEqualCanonicalizing([['office_cancel', 'rejected', 2500, 0, 0], ['office_cancel', 'approved', 1750, 0, 1750]])
            ->and(Pay::balances())->toBe([1100 => 4000, 2100 => 1800, 2210 => 1750, 4110 => 450])->and(($this->doctorGave)())->toBe(['clawed_back_taka' => 1400, 'base_taka' => 1750]);
    });

    it('cannot be stretched by any caller: more than the rows say is a fault of ours, and nothing is booked', function (): void {
        ($this->payDue)($this->user);
        $books = Pay::balances();
        $asked = Refund::query()->where('status', 'requested')->get();
        $pays = fn () => DB::transaction(function () use ($asked): void {
            $money = app(ConsultMoneyReader::class)->lock(app(BookingDebts::class)->lock($this->booking->id), $asked->modelKeys());
            app(OpenRefund::class)->forConsult(new ConsultRefund($this->booking->id, 'booking', $this->booking->id, 'office_cancel', $this->booking->id, 2501, 2501, 2501,
                weAlone: false, bp: 10000, toCard: true, requestedBy: $this->ann->id, approvedBy: $this->ben->id, needsSecond: true), $money, $asked);
        });

        expect($pays)->toThrow(LogicException::class, 'agreed')->and(Pay::refunds())->toBe([['office_cancel', 'requested', 2500, 0, 0]])->and(Pay::balances())->toBe($books);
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
