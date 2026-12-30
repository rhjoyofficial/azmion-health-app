<?php

declare(strict_types=1);

use App\Core\Http\ETag;
use App\Models\User;
use App\Modules\Booking\Actions\Booking\CancelBooking;
use App\Modules\Booking\Actions\Booking\ConfirmBooking;
use App\Modules\Booking\Contracts\CallPresence;
use App\Modules\Booking\Contracts\Presence;
use App\Modules\Booking\Enums\ConfirmAnswer;
use App\Modules\Booking\Events\BookingCancelled;
use App\Modules\Booking\Events\UnpaidBookingEnded;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\BookingMoney;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Booking\Support\CancelBy;
use App\Modules\Booking\Support\LineEnd;
use App\Modules\Booking\Support\PaidBy;
use App\Modules\Booking\Support\PatientLine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BookingFixtures;
use Tests\Support\QueueFixtures as Q;
use Tests\Support\RosterFixtures;

/* Into the line with a payment, and out of it (plan-WP-12 decisions 22, 29, 40). */

beforeEach(function (): void {
    Queue::fake();
    $this->clock = Q::boot();
    $this->doctor = RosterFixtures::doctor();
    $this->shift = Q::shift($this->doctor);
    [$this->user, $this->person] = BookingFixtures::patient();
    $this->booking = Q::unpaid($this->user, $this->person);
});

function w12b_leave(object $test, ?int $shown, ?string $to = null): Booking
{
    return app(CancelBooking::class)->handle($test->booking->id, CancelBy::leave($test->user, $shown, $to));
}

describe('a payment', function (): void {
    it('puts the patient into the line once', function (): void {
        $pay = fn (): ConfirmAnswer => app(ConfirmBooking::class)->handle($this->booking->id, PaidBy::free());
        expect($pay())->toBe(ConfirmAnswer::Confirmed)->and($pay())->toBe(ConfirmAnswer::Already)
            ->and(Q::state($this->booking))->toBe(['in_queue', 'waiting', null, 'waiting'])
            ->and(Q::entry($this->booking)->estimated_wait_s)->toBe(480)
            ->and(Q::told('booking.queue_in_line'))->toBe(1);
    });

    it('brings back a booking whose minutes were over, while a shift runs', function (): void {
        DB::table('bookings')->where('id', $this->booking->id)->update(['status' => 'expired']);
        expect(app(ConfirmBooking::class)->handle($this->booking->id, PaidBy::free()))->toBe(ConfirmAnswer::Retaken)->and(Q::state($this->booking)[1])->toBe('waiting');
    });

    it('goes back whole when no shift runs, or the person stands in the line already', function (Closure $given): void {
        $given->call($this);
        expect(app(ConfirmBooking::class)->handle($this->booking->id, PaidBy::free()))->toBe(ConfirmAnswer::TooLate)
            ->and(Q::state($this->booking))->toBe(['expired', 'none', 'hold_expired_paid 10000', 'pending_payment'])
            ->and(Q::told('booking.queue_paid_too_late'))->toBe(1);
    })->with([
        'no shift' => [function (): void {
            DB::table('duty_shifts')->update(['ends_at' => now()]);
        }],
        'in the line already' => [function (): void {
            DB::table('bookings')->where('id', $this->booking->id)->update(['status' => 'expired']);
            Q::paid(Q::unpaid($this->user, $this->person));
        }],
    ]);
});

describe('leaving', function (): void {
    it('costs nothing before a doctor said yes', function (bool $isOffered): void {
        Q::paid($this->booking);
        if ($isOffered) {
            Q::tick();
        }
        Event::fake([BookingCancelled::class]);
        w12b_leave($this, 10000);
        expect(Q::state($this->booking))->toBe(['cancelled', 'left', 'queue_left 10000', 'cancelled'])->and(Q::seat($this->shift, $this->doctor))->toBe('available');
        Event::assertDispatchedTimes(BookingCancelled::class, 1);
        // The answer was lost, so the page sends it again.
        expect(w12b_leave($this, 10000)->status)->toBe('cancelled');
    })->with(['waiting' => [false], 'offered' => [true]]);

    it('costs half after the yes and frees the doctor', function (): void {
        Q::paid($this->booking);
        Q::tick();
        Q::taken($this->booking, $this->doctor);
        expect(fn () => w12b_leave($this, 10000))->toThrow(BookingProblem::class, 'share_changed');
        w12b_leave($this, 5000);
        expect(Q::state($this->booking))->toBe(['cancelled', 'left', 'queue_left 5000', 'cancelled'])->and(Q::seat($this->shift, $this->doctor))->toBe('available');
    });

    it('gives everything back when the minutes of the doctor are over and nobody knows of a doctor', function (Presence $presence, int $bp): void {
        Q::paid($this->booking);
        Q::tick();
        Q::taken($this->booking, $this->doctor);
        app()->instance(CallPresence::class, new class($presence) implements CallPresence
        {
            public function __construct(private Presence $presence) {}

            public function of(string $bookingId): Presence
            {
                return $this->presence;
            }
        });
        $this->clock->advance('5 minutes');
        w12b_leave($this, $bp);
        expect(Q::state($this->booking)[2])->toBe("queue_left {$bp}");
    })->with([[Presence::Unknown, 10000], [Presence::DoctorMissing, 10000], [Presence::Both, 5000], [Presence::PatientMissing, 5000]]);

    it('ends an unpaid one without a debt, and says so when it was paid meanwhile', function (): void {
        Event::fake([UnpaidBookingEnded::class]);
        w12b_leave($this, null);
        expect(Q::state($this->booking))->toBe(['cancelled', 'none', null, 'cancelled']);
        Event::assertDispatchedTimes(UnpaidBookingEnded::class, 1);

        $this->booking = Q::paid(Q::unpaid($this->user, $this->person));
        expect(fn () => w12b_leave($this, null))->toThrow(BookingProblem::class, 'share_changed');
    });

    it('is refused once the consult has begun or ended', function (string $status): void {
        DB::table('bookings')->where('id', $this->booking->id)->update(['status' => $status]);
        expect(fn () => w12b_leave($this, 10000))->toThrow(BookingProblem::class, 'not_open_any_more');
    })->with(['in_call', 'completed', 'expired']);
});

it('knows a gift of the office from what the rule gives, also for an instant consult', function (): void {
    Q::paid($this->booking);
    Q::tick();
    Q::taken($this->booking, $this->doctor);
    $office = User::factory()->create(['account_kind' => 'staff']);
    app(CancelBooking::class)->handle($this->booking->id, CancelBy::office($office, true, null, 'The line was broken for an hour.', ETag::forModel($this->booking->refresh())));
    expect(Q::state($this->booking)[2])->toBe('office_cancel 10000')
        ->and(app(BookingMoney::class)->lock($this->booking->id)?->ruleBp)->toBe(5000);
});

it('ends a held consult: the entry is done and the doctor is free', function (): void {
    Q::paid($this->booking);
    Q::tick();
    Q::taken($this->booking, $this->doctor);
    DB::table('bookings')->where('id', $this->booking->id)->update(['status' => 'in_call']);
    $this->clock->advance('7 minutes');
    expect(app(PatientLine::class)->end($this->booking->id, fn (): LineEnd => LineEnd::held()))->toBeTrue()
        ->and(Q::state($this->booking))->toBe(['completed', 'done', null, 'waiting'])
        ->and(Q::seat($this->shift, $this->doctor))->toBe('available')
        ->and(Q::entry($this->booking)->ended_at?->equalTo(now()))->toBeTrue();
});

it('makes the seat away when the patient is put back by hand, so the same doctor is not asked at once', function (): void {
    Q::paid($this->booking);
    Q::tick();
    Q::taken($this->booking, $this->doctor);
    expect(app(PatientLine::class)->backInLine($this->booking->id, 'supervisor', 30))->toBeTrue()
        ->and(app(PatientLine::class)->backInLine($this->booking->id, 'supervisor', 30))->toBeFalse()
        ->and(Q::seat($this->shift, $this->doctor))->toBe('away')->and(Q::told('booking.queue_back_in_line'))->toBe(1);
    Q::tick();
    expect(Q::entry($this->booking)->status)->toBe('waiting');
});
