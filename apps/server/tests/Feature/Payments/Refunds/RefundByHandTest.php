<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Booking\Actions\Booking\CancelBooking;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\CancelBy;
use App\Modules\Payments\Actions\Refunds\DecideRefund;
use App\Modules\Payments\Actions\Refunds\RefundByHand;
use App\Modules\Payments\Actions\Refunds\SettleBookingDebts;
use App\Modules\Payments\Events\RefundDecided;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\DoctorEarning;
use App\Modules\Payments\Models\PatientDue;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Models\RefundRequest;
use App\Modules\Payments\Support\ConsultMoney;
use App\Modules\Payments\Support\HandRefund;
use App\Modules\Payments\Support\HandRefundDesk;
use App\Modules\Payments\Support\PaidBasket;
use App\Modules\Payments\Support\Postings;
use App\Modules\Payments\Support\RefundPart;
use App\Modules\Payments\Support\RefundParts;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\RefundFixtures as Back;

uses(RefreshDatabase::class);

/*
 * A refund by hand (plan-WP-13 decisions 26, 27 and 44). 500 taka were paid, 400 are the doctor's, 100 are ours. Whoever asks, whoever
 * agrees and whoever gets the money are three people.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    [$this->ann, $this->ben] = [OfficeFixtures::office(['FIN'], 'Ann Office'), OfficeFixtures::office(['FIN'], 'Ben Office')];
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = CalendarFixtures::doctor();
    $this->paid = function (int $feeTaka = 500, string $at = '2027-01-17 09:00', ?User $payer = null): Booking {
        $booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, $at));
        DB::table('bookings')->where('id', $booking->id)->update(['fee_taka' => $feeTaka]);
        Pay::paid($payer ?? $this->user, $booking->id, shown: $feeTaka);

        return $booking->refresh();
    };
    /** The consult is over. */
    $this->over = fn (Booking $booking): int => DB::table('bookings')->where('id', $booking->id)->update(['status' => 'completed']);
    $this->basketOf = fn (Booking $booking): string => (string) Checkout::query()->where('purpose_id', $booking->id)->whereIn('status', ['paid', 'partially_refunded', 'refunded'])->sole()->id;
    /** @return bool done; false: it waits for a second person */
    $this->give = function (Booking $booking, ?int $taka, int $left = 500, bool $weAlone = false, ?User $by = null, string $note = 'The line broke down.'): bool {
        app()->forgetScopedInstances();
        $done = app(RefundByHand::class)->handle($by ?? $this->ann, new HandRefund(($this->basketOf)($booking), 'complaint', $note, $taka, $weAlone, $left));
        Pay::commitChecks();

        return $done;
    };
    $this->decide = function (bool $agrees, ?User $by = null): void {
        app()->forgetScopedInstances();
        app(DecideRefund::class)->handle($by ?? $this->ben, Refund::query()->where('status', 'requested')->orderBy('id')->firstOrFail()->id, $agrees);
        Pay::commitChecks();
    };
    $this->word = fn (Closure $do): string => Pay::problem($do)->problem;
});

describe('who bears it', function (): void {
    it('as the rule: the doctor gives back their part', function (): void {
        $booking = ($this->paid)();
        ($this->over)($booking);
        expect(($this->give)($booking, 250))->toBeTrue()->and(Pay::refunds())->toBe([['complaint', 'approved', 250, 0, 250]])
            ->and(Pay::balances())->toBe([1100 => 500, 2100 => 200, 2210 => 250, 4110 => 50]);
        ($this->give)($booking, null, left: 250);
        expect(Pay::balances())->toBe([1100 => 500, 2210 => 500])->and(Checkout::query()->sole()->status)->toBe('refunded');
    });

    it('we alone: the doctor keeps everything, and what is more than ours is goodwill', function (): void {
        ($this->give)(($this->paid)(), 250, weAlone: true);
        expect(Pay::balances())->toBe([1100 => 500, 2100 => 400, 2210 => 250, 5150 => 150]);
    });

    it('is only us before the consult is over, because it may still go to another doctor', function (): void {
        $booking = ($this->paid)();
        expect(($this->word)(fn () => ($this->give)($booking, 100)))->toBe('only_we_alone')->and(Refund::query()->count())->toBe(0);
    });

    it('we alone first, then the rule gives everything back: nobody gets more than was paid', function (): void {
        $booking = ($this->paid)();
        ($this->give)($booking, 200, weAlone: true);
        MyBookingFixtures::cancel($this->user, $booking->id, 10000, 'original_method');
        app(SettleBookingDebts::class)->handle($booking->id);
        expect(array_column(Pay::refunds(), 2))->toBe([200, 300])
            // Our 100 and 100 of goodwill went first; then the doctor gave back 400 for the 300 that were left.
            ->and(Pay::balances())->toBe([1100 => 500, 2210 => 500, 4110 => 100, 5150 => 100]);
    });
});

describe('how much', function (): void {
    it('is never more than what is left, over all refunds of the payment', function (): void {
        $booking = ($this->paid)();
        expect(($this->word)(fn () => ($this->give)($booking, 501, weAlone: true)))->toBe('too_much')->and(($this->word)(fn () => ($this->give)($booking, 0, weAlone: true)))->toBe('too_much');
        ($this->give)($booking, 300, weAlone: true);
        expect(($this->word)(fn () => ($this->give)($booking, 201, left: 200, weAlone: true)))->toBe('too_much');
        ($this->give)($booking, 200, left: 200, weAlone: true);
        expect(($this->word)(fn () => ($this->give)($booking, null, left: 0, weAlone: true)))->toBe('nothing_to_refund')
            ->and((int) Refund::query()->sum('cash_taka'))->toBe(500);
    });

    it('is refused when the page showed another sum: the second press, and the second person who presses, are told', function (): void {
        $booking = ($this->paid)();
        ($this->give)($booking, 100, weAlone: true);
        $problem = Pay::problem(fn () => ($this->give)($booking, 100, weAlone: true, by: $this->ben));
        expect([$problem->problem, $problem->facts])->toBe(['left_changed', ['left_taka' => 400]])->and(Refund::query()->count())->toBe(1);
    });

    it('closes the open due first, then money goes', function (): void {
        $booking = ($this->paid)();
        $due = Pay::pass($booking, 600);
        ($this->give)($booking, 250, left: 600, weAlone: true);
        expect($due->refresh()->status)->toBe('netted')->and(Pay::refunds())->toBe([['complaint', 'approved', 150, 0, 150]]);
    });

    it('closes the due alone when it is as large, and no money leaves', function (): void {
        $booking = ($this->paid)();
        $due = Pay::pass($booking, 600);
        expect(($this->give)($booking, 100, left: 600, weAlone: true))->toBeTrue()->and($due->refresh()->status)->toBe('netted')->and(Pay::refunds())->toBe([]);
    });

    it('waits while a due of the booking lies at the bank', function (): void {
        $booking = ($this->paid)();
        Pay::pass($booking, 600);
        $next = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-18 09:00'));
        Pay::start($this->user, $next->id, shown: 600);
        expect(($this->word)(fn () => ($this->give)($booking, 100, left: 600, weAlone: true)))->toBe('due_in_basket');
    });

    it('goes back the way it came, card first, to whoever paid', function (): void {
        Pay::wallet($this->user->id, 120);
        $booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-17 09:00'));
        Pay::paid($this->user, $booking->id, useWallet: true, shown: 380);
        ($this->give)($booking, 400, weAlone: true);
        expect(Pay::refunds())->toBe([['complaint', 'approved', 400, 20, 380]]);
    });

    it('goes into the wallet when the website gives everything there', function (): void {
        Pay::set('refunds.destination', 'wallet');
        ($this->give)(($this->paid)(), 200, weAlone: true);
        expect(Pay::refunds())->toBe([['complaint', 'succeeded', 200, 200, 0]]);
    });

    it('marks the payment when the money has arrived: a part, then all', function (): void {
        $booking = ($this->paid)();
        foreach ([[200, 500, 'partially_refunded'], [300, 300, 'refunded']] as [$taka, $left, $status]) {
            ($this->give)($booking, $taka, left: $left, weAlone: true);
            $this->clock->advance('10 minutes');
            Back::due();
            $this->clock->advance('6 hours');
            Back::due();
            expect(Payment::query()->sole()->status)->toBe($status);
        }
        expect(Pay::balances())->toBe([2100 => 400, 5150 => 400]);
    });
});

describe('the second person', function (): void {
    it('is needed above the sum: nothing moves until somebody else agrees', function (): void {
        $booking = ($this->paid)(5000);
        Event::fake([RefundDecided::class]);
        expect(($this->give)($booking, 2001, left: 5000, weAlone: true))->toBeFalse()->and(Pay::refunds())->toBe([['complaint', 'requested', 2001, 0, 0]])
            ->and(Pay::balances())->toBe([1100 => 5000, 2100 => 4000, 4110 => 1000]);
        Event::assertNotDispatched(RefundDecided::class);
        expect(($this->word)(fn () => ($this->decide)(true, $this->ann)))->toBe('second_person_same');
        ($this->decide)(true);
        expect(Pay::refunds())->toBe([['complaint', 'approved', 2001, 0, 2001]])->and(Refund::query()->sole()->only(['requested_by', 'approved_by']))->toBe(['requested_by' => $this->ann->id, 'approved_by' => $this->ben->id])
            ->and(Pay::balances())->toBe([1100 => 5000, 2100 => 4000, 2210 => 2001, 5150 => 1001]);
    });

    it('lets go what they saw and never more, whatever became of the open due meanwhile', function (string $meanwhile, int $leaves, int $fromDoctor, array $books): void {
        $booking = ($this->paid)(5000);
        $due = Pay::pass($booking, 6000);
        ($this->over)($booking);
        // 3,500 go back: 1,000 of them close the due, so Ben sees 2,500.
        expect(($this->give)($booking, 3500, left: 6000))->toBeFalse();
        $asked = Refund::query()->sole();
        expect($asked->amount_taka)->toBe(2500);
        match ($meanwhile) {
            'nothing' => null,
            'it is waived' => DB::transaction(fn () => $due->forceFill(['status' => 'waived', 'waived_by' => $this->ben->id, 'waive_reason' => 'A gift of the house.',
                'settled_entry_id' => app(Postings::class)->dueWaived($due->id, $due->payer_user_id, 1000, $this->ben->id)])->save()),
            'it is paid with the next booking, by a caregiver' => (function (): void {
                $caregiver = BookingFixtures::caregiver($this->person, ['bookings', 'payments', 'consult_on_behalf']);
                Pay::paid($caregiver, Pay::booked($caregiver, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-18 09:00'))->id, shown: 1500);
            })(),
            'one more comes' => Pay::due($booking, 500),
        };
        if ($meanwhile === 'it is paid with the next booking, by a caregiver') {
            expect($due->refresh()->status)->toBe('paid');
        }

        ($this->decide)(true);

        $row = Refund::query()->sole();
        $audited = DB::table('audit_logs')->where('subject_id', $row->id)->whereIn('action', ['refund.requested', 'refund.approved'])->orderBy('id')->get(['action', 'after']);
        $sums = array_map(static fn (string $after): int => json_decode($after, true)['amount_taka'], array_combine($audited->pluck('action')->all(), $audited->pluck('after')->all()));
        expect($row->only(['id', 'checkout_id', 'payment_id', 'amount_taka', 'to_send_taka', 'doctor_clawback_taka']))->toBe(['id' => $asked->id, 'checkout_id' => $asked->checkout_id,
            'payment_id' => $asked->payment_id, 'amount_taka' => $leaves, 'to_send_taka' => $leaves, 'doctor_clawback_taka' => min($leaves, $fromDoctor)])
            ->and(DoctorEarning::query()->where('booking_id', $booking->id)->whereNull('ended_at')->sole()->clawed_back_taka)->toBe($fromDoctor)
            ->and(Checkout::query()->findOrFail($asked->checkout_id)->refunded_taka)->toBe($leaves)
            ->and(Pay::balances())->toBe($books)
            ->and($sums)->toBe(['refund.requested' => 2500, 'refund.approved' => $leaves])->and($leaves)->toBeLessThanOrEqual(2500);
    })->with([
        'nothing changed' => ['nothing', 2500, 2800, [1100 => 5000, 2100 => 2000, 2210 => 2500, 4110 => 500]],
        'waived' => ['it is waived', 2500, 2000, [1100 => 5000, 2100 => 2800, 2210 => 2500, 4110 => 1000, 5120 => 1000, 5150 => 300]],
        'paid in another basket' => ['it is paid with the next booking, by a caregiver', 2500, 2000, [1100 => 6500, 2100 => 3200, 2210 => 2500, 4110 => 800]],
        'a new due' => ['one more comes', 2000, 2800, [1100 => 5000, 2100 => 2000, 2210 => 2000, 4110 => 1000]],
    ]);

    it('never lets go more than was asked for, when the rest could come out of another basket', function (): void {
        $booking = ($this->paid)(5000);
        $due = Pay::pass($booking, 6000);
        ($this->over)($booking);
        // Everything goes back: 1,000 close the due, so Ben sees the 5,000 of the first basket, which has no room for more.
        expect(($this->give)($booking, 6000, left: 6000))->toBeFalse()->and(Refund::query()->sole()->amount_taka)->toBe(5000);
        $caregiver = BookingFixtures::caregiver($this->person, ['bookings', 'payments', 'consult_on_behalf']);
        Pay::paid($caregiver, Pay::booked($caregiver, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-18 09:00'))->id, shown: 1500);
        expect($due->refresh()->status)->toBe('paid');

        ($this->decide)(true);

        // No rule of the database stops a second row for the caregiver: each basket by itself gives back less than it took in.
        expect((int) Refund::query()->sum('amount_taka'))->toBe(5000)->and(Pay::refunds())->toBe([['complaint', 'approved', 5000, 0, 5000]])
            ->and(Checkout::query()->where('payer_user_id', $caregiver->id)->sole()->refunded_taka)->toBe(0)
            ->and(Pay::balances())->toBe([1100 => 6500, 2100 => 1200, 2210 => 5000, 4110 => 300]);
    });

    it('ends without money when a new due is larger than what goes back', function (): void {
        $booking = ($this->paid)(5000);
        Pay::pass($booking, 6000);
        ($this->over)($booking);
        ($this->give)($booking, 3500, left: 6000);
        Pay::due($booking, 4000);
        ($this->decide)(true);
        expect(Pay::refunds())->toBe([['complaint', 'rejected', 2500, 0, 0]])->and((int) PatientDue::query()->where('status', 'open')->sole()->owed_taka)->toBe(1500)
            ->and(Pay::balances())->toBe([1100 => 5000, 1200 => 1500, 2100 => 2000, 4110 => 4500]);
    });

    it('keeps its place while everything else goes back another way, and all of it together is what was paid', function (string $way): void {
        $booking = ($this->paid)(5000);
        ($this->give)($booking, 3000, left: 5000, weAlone: true);
        if ($way === 'the patient cancels') {
            MyBookingFixtures::cancel($this->user, $booking->id, 10000, 'original_method');
            app(SettleBookingDebts::class)->handle($booking->id);
        } else {
            ($this->give)($booking, 2000, left: 2000, weAlone: true);
        }
        while (Refund::query()->where('status', 'requested')->exists()) {
            ($this->decide)(true);
        }
        expect(array_map(static fn (array $row): array => [$row[1], $row[2]], Pay::refunds()))->toBe([['approved', 3000], ['approved', 2000]])->and(Pay::balances()[2210])->toBe(5000)
            ->and(Checkout::query()->sole()->status)->toBe('refunded');
    })->with(['the patient cancels', 'another one by hand']);

    it('ends the request and says so when nothing is left to give, and tries no refund of 0 taka', function (): void {
        // The basket of the second booking also paid a due of the first one, so its sum alone does not protect the money of the booking.
        Pay::pass(($this->paid)(), 3500);
        $booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-18 09:00'));
        DB::table('bookings')->where('id', $booking->id)->update(['fee_taka' => 5000]);
        Pay::paid($this->user, $booking->id, shown: 8000);
        ($this->give)($booking->refresh(), 3000, left: 5000, weAlone: true);
        $asked = Refund::query()->sole();
        // No Action does this: each one counts the rows that wait. Here all 5,000 went back past them.
        Refund::factory()->walkedTo('approved')->create(['checkout_id' => $asked->checkout_id, 'payment_id' => $asked->payment_id, 'booking_id' => $booking->id,
            'amount_taka' => 5000, 'cash_taka' => 5000, 'to_send_taka' => 5000]);
        DB::table('checkouts')->where('id', $asked->checkout_id)->update(['refunded_taka' => 5000, 'status' => 'partially_refunded']);
        $books = Pay::balances();

        $problem = Pay::problem(fn () => ($this->decide)(true));

        expect([$problem->problem, $problem->status])->toBe(['nothing_waits', 409])->and($asked->refresh()->status)->toBe('rejected')
            ->and(Refund::query()->count())->toBe(2)->and(Pay::balances())->toBe($books)
            ->and(DB::table('audit_logs')->where('subject_id', $asked->id)->where('action', 'refund.rejected')->count())->toBe(1)
            ->and(($this->word)(fn () => app(DecideRefund::class)->handle($this->ben, $asked->id, true)))->toBe('nothing_waits');
    });

    it('gives back over the baskets that were asked about, each up to its sum, before any other', function (): void {
        $basket = static fn (string $id, int $room): PaidBasket => new PaidBasket($id, "payer of {$id}", $room, "payment of {$id}", $room);
        $row = static fn (string $id, int $taka): Refund => new Refund(['checkout_id' => $id, 'amount_taka' => $taka]);
        // B was paid first, but by somebody who was not asked about; C has more room than was asked.
        $money = new ConsultMoney(9000, false, [$basket('b', 700), $basket('c', 3000), $basket('d', 500)], new Collection, null);
        [$sorted, $may] = HandRefundDesk::askedFirst($money, new Collection([$row('c', 2000), $row('d', 500)]));
        $parts = static fn (int $taka): array => array_map(static fn (RefundPart $part): array => [$part->checkoutId, $part->amountTaka], RefundParts::overBaskets($taka, true, $sorted->baskets));

        expect($may)->toBe(2500)->and($sorted->paidNetTaka())->toBe($money->paidNetTaka())
            ->and($parts(2500))->toBe([['c', 2000], ['d', 500]])->and($parts(600))->toBe([['c', 600]]);
    });

    it('is not needed at the sum itself', function (): void {
        expect(($this->give)(($this->paid)(5000), 2000, left: 5000, weAlone: true))->toBeTrue();
    });

    it('is needed for the second of 1,900 in one day, also for another booking', function (): void {
        [$one, $two] = [($this->paid)(1900), ($this->paid)(1900, '2027-01-18 09:00')];
        expect(($this->give)($one, 1900, left: 1900, weAlone: true))->toBeTrue()->and(($this->give)($two, 1900, left: 1900, weAlone: true, by: $this->ben))->toBeFalse();
    });

    it('is not needed when only a due is closed, whatever was given that day', function (): void {
        ($this->give)(($this->paid)(2000, '2027-01-18 09:00'), 2000, left: 2000, weAlone: true);
        $more = ($this->paid)(500, '2027-01-19 09:00');
        Pay::pass($more, 600);
        expect(($this->give)($more, 100, left: 600, weAlone: true))->toBeTrue();
    });

    it('says no: nothing was booked, and the money can go another way', function (): void {
        $booking = ($this->paid)(5000);
        ($this->give)($booking, 3000, left: 5000, weAlone: true);
        ($this->decide)(false);
        expect(Pay::refunds())->toBe([['complaint', 'rejected', 3000, 0, 0]])->and(Pay::balances())->toBe([1100 => 5000, 2100 => 4000, 4110 => 1000])
            ->and(($this->give)($booking, 1000, left: 5000, weAlone: true))->toBeTrue();
    });

    it('holds the place while it waits: nobody gives the same money meanwhile', function (): void {
        $booking = ($this->paid)(5000);
        ($this->give)($booking, 4000, left: 5000, weAlone: true);
        expect(($this->word)(fn () => ($this->give)($booking, 1001, left: 1000, weAlone: true)))->toBe('too_much');
    });

    it('decides once: the next one is told', function (): void {
        ($this->give)(($this->paid)(5000), 3000, left: 5000, weAlone: true);
        $id = Refund::query()->sole()->id;
        ($this->decide)(true);
        expect(($this->word)(fn () => app(DecideRefund::class)->handle($this->ben, $id, false)))->toBe('nothing_waits');
    });

    it('cannot agree for somebody who may not ask any more, and can always say no', function (): void {
        ($this->give)(($this->paid)(5000), 3000, left: 5000, weAlone: true);
        $this->ann->forceFill(['status' => 'locked'])->save();
        expect(($this->word)(fn () => ($this->decide)(true)))->toBe('asker_may_not');
        ($this->decide)(false);
        expect(array_column(Pay::refunds(), 1))->toBe(['rejected']);
    });

    it('never runs out: after a month it still waits', function (): void {
        ($this->give)(($this->paid)(5000), 3000, left: 5000, weAlone: true);
        $this->clock->advance('30 days');
        ($this->decide)(true);
        expect(array_column(Pay::refunds(), 1))->toBe(['approved']);
    });

    it('answers an office cancel above the rule as well', function (): void {
        $booking = ($this->paid)(5000);
        $this->clock->set('2027-01-16 17:00:00');
        $ops = OfficeFixtures::office(['OPS', 'FIN'], 'Cem Office');
        app()->forgetScopedInstances();
        app(CancelBooking::class)->handle($booking->id, CancelBy::office($ops, true, null, 'The patient called.', MyBookingFixtures::version($booking->id)));
        app()->forgetScopedInstances();
        app(SettleBookingDebts::class)->handle($booking->id);
        ($this->decide)(true);
        expect(Pay::refunds())->toBe([['office_cancel', 'approved', 5000, 0, 5000]])->and($booking->refresh()->refund_settled_at)->not->toBeNull();
    });
});

describe('the own side', function (): void {
    it('neither asks nor agrees, with whichever login', function (string $tie): void {
        $mine = $tie === 'the payer' ? $this->user : BookingFixtures::caregiver($this->person, ['bookings']);
        $booking = ($this->paid)(5000);
        Pay::samePhone($this->ann, $mine);
        expect(($this->word)(fn () => ($this->give)($booking, 100, left: 5000, weAlone: true)))->toBe('own_money');
        $cem = OfficeFixtures::office(['FIN'], 'Cem Office');
        ($this->give)($booking, 3000, left: 5000, weAlone: true, by: $this->ben);
        expect(($this->word)(fn () => ($this->decide)(true, $this->ann)))->toBe('own_money')->and(($this->word)(fn () => ($this->decide)(false, $this->ann)))->toBe('own_money');
        ($this->decide)(true, $cem);
        expect(array_column(Pay::refunds(), 1))->toBe(['approved']);
    })->with(['the payer', 'a caregiver']);

    it('that began after the request stops a yes', function (): void {
        ($this->give)(($this->paid)(5000), 3000, left: 5000, weAlone: true);
        Pay::samePhone($this->ann, BookingFixtures::caregiver($this->person, ['bookings']));
        expect(($this->word)(fn () => ($this->decide)(true)))->toBe('own_money');
        ($this->decide)(false);
        expect(array_column(Pay::refunds(), 1))->toBe(['rejected']);
    });
});

it('is for whoever holds the right, and for a basket that was bought', function (): void {
    $booking = ($this->paid)();
    expect(fn () => ($this->give)($booking, 100, weAlone: true, by: OfficeFixtures::office(['OPS'], 'Cem Office')))->toThrow(AuthorizationException::class);
    $open = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-18 09:00'));
    Pay::start($this->user, $open->id);
    $id = Checkout::query()->where('purpose_id', $open->id)->sole()->id;
    expect(fn () => app(RefundByHand::class)->handle($this->ann, new HandRefund($id, 'admin', 'Ten letters.', 100, true, 500)))->toThrow(NotFoundHttpException::class);
});

it('writes why into the row, and the log says that somebody asked, not what they wrote', function (): void {
    ($this->give)(($this->paid)(), 100, weAlone: true, note: 'Said the fever came back.');
    expect(Refund::query()->sole()->rule_snapshot)->toMatchArray(['note' => 'Said the fever came back.', 'we_alone' => true, 'back_taka' => 100])
        ->and(DB::table('audit_logs')->whereRaw("audit_logs::text LIKE '%fever%'")->count())->toBe(0);
});

it('answers the open request of the patient for this basket', function (): void {
    $booking = ($this->paid)(5000);
    $request = RefundRequest::query()->create(['checkout_id' => ($this->basketOf)($booking), 'asked_by' => $this->user->id, 'for_user_id' => $this->user->id, 'reason' => 'The line broke down.', 'status' => 'open']);
    ($this->give)($booking, 3000, left: 5000, weAlone: true);
    // Nobody has agreed yet, so nobody has answered.
    expect($request->refresh()->status)->toBe('open');
    ($this->decide)(true);
    expect($request->refresh()->only(['status', 'refund_id']))->toBe(['status' => 'answered', 'refund_id' => Refund::query()->sole()->id]);
});

it('raises one signal when one payer gets three refunds by hand or for late cancels in 30 days, and blocks nothing', function (): void {
    $signals = fn (): array => DB::table('fraud_signals')->where('signal', 'repeated_refunds')->get(['subject_type', 'subject_id', 'status'])->map(fn (object $one): array => (array) $one)->all();
    $booking = ($this->paid)();
    ($this->give)($booking, 10, weAlone: true);
    ($this->give)($booking, 10, left: 490, weAlone: true);
    $late = ($this->paid)(500, '2027-01-16 09:00');
    MyBookingFixtures::cancel($this->user, $late->id, 5000, 'original_method');
    expect($signals())->toBe([]);
    app(SettleBookingDebts::class)->handle($late->id);
    expect($signals())->toBe([['subject_type' => 'user', 'subject_id' => $this->user->id, 'status' => 'open']]);
    ($this->give)($booking, 10, left: 480, weAlone: true);
    expect($signals())->toHaveCount(1)->and(Refund::query()->count())->toBe(4);
});

it('does not count a refund that is older than 30 days, nor a cancel in time', function (): void {
    $booking = ($this->paid)();
    ($this->give)($booking, 10, weAlone: true);
    DB::table('refunds')->update(['created_at' => '2026-12-16 05:59:00+00']);
    ($this->give)($booking, 10, left: 490, weAlone: true);
    ($this->give)($booking, 10, left: 480, weAlone: true);
    MyBookingFixtures::cancel($this->user, $booking->id, 10000, 'original_method');
    app(SettleBookingDebts::class)->handle($booking->id);
    expect(Refund::query()->count())->toBe(4)->and(DB::table('fraud_signals')->count())->toBe(0);
});
