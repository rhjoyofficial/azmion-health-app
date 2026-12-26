<?php

declare(strict_types=1);

use App\Modules\Booking\Actions\Booking\ConfirmBooking;
use App\Modules\Booking\Enums\ConfirmAnswer;
use App\Modules\Booking\Events\BookingConfirmed;
use App\Modules\Booking\Jobs\ReleaseUnpaidBookingsJob;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\PaidBy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\FlowsFixtures;

uses(RefreshDatabase::class);

/*
 * The one door to "confirmed" and the job that lets unpaid times go (plan-WP-12 decisions 21 to 23). Every payment gives the
 * consult or writes what is owed back, and the same payment told twice changes nothing.
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    Event::fake([BookingConfirmed::class]);
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = CalendarFixtures::doctor();
    $this->slot = BookingFixtures::slot($this->doctor, '2027-01-17 09:00');
    $this->booking = BookingFixtures::held($this->user, $this->person->id, $this->slot);
});

function wp12a_pays(string $bookingId): ConfirmAnswer
{
    app()->forgetScopedInstances();

    return app(ConfirmBooking::class)->handle($bookingId, PaidBy::checkout('checkout'));
}

function wp12a_runs_out(): void
{
    test()->clock->advance('11 minutes');
    app()->call([new ReleaseUnpaidBookingsJob, 'handle']);
}

/** Every column of the booking, its slot and its consult, and how many rows of history and audit there are. */
function wp12a_picture(string $bookingId): array
{
    return [
        (array) DB::table('bookings')->where('id', $bookingId)->first(), DB::table('slots')->orderBy('id')->get(['id', 'status', 'booking_id'])->toArray(),
        DB::table('consults')->where('booking_id', $bookingId)->value('status'), DB::table('booking_status_history')->count(),
        DB::table('audit_logs')->where('action', 'like', 'booking.%')->count(), DB::table('notifications')->count(),
    ];
}

/** The payment is told twice: the answer, then "already" and not one changed value. */
function wp12a_twice(string $bookingId, ConfirmAnswer $answer): void
{
    expect(wp12a_pays($bookingId))->toBe($answer);
    $after = wp12a_picture($bookingId);
    expect(wp12a_pays($bookingId))->toBe(ConfirmAnswer::Already)->and(wp12a_picture($bookingId))->toEqual($after);
}

it('paid in time: the consult is theirs', function (): void {
    wp12a_twice($this->booking->id, ConfirmAnswer::Confirmed);

    expect(BookingFixtures::state($this->booking->id))->toBe(['confirmed', null, 'waiting'])
        ->and((array) DB::table('slots')->where('id', $this->slot)->first(['status', 'booking_id', 'hold_expires_at']))
        ->toBe(['status' => 'booked', 'booking_id' => $this->booking->id, 'hold_expires_at' => null]);
    Event::assertDispatchedTimes(BookingConfirmed::class, 1);
});

it('paid late and the time is still free: it is taken again', function (): void {
    wp12a_runs_out();
    expect(BookingFixtures::state($this->booking->id))->toBe(['expired', null, 'pending_payment'])
        ->and(CalendarFixtures::state($this->slot)[0])->toBe('open');

    wp12a_twice($this->booking->id, ConfirmAnswer::Retaken);
    expect(BookingFixtures::state($this->booking->id))->toBe(['confirmed', null, 'waiting'])->and(CalendarFixtures::state($this->slot)[0])->toBe('booked');
});

it('paid late and somebody else has the time: everything is owed back', function (): void {
    wp12a_runs_out();
    [$other, $person] = BookingFixtures::patient();
    app()->forgetScopedInstances();
    BookingFixtures::held($other, $person->id, $this->slot);

    wp12a_twice($this->booking->id, ConfirmAnswer::TooLate);
    expect(BookingFixtures::state($this->booking->id))->toBe(['expired', 'hold_expired_paid', 'pending_payment'])
        ->and(Booking::query()->findOrFail($this->booking->id)->refund_bp)->toBe(10000)
        ->and(CalendarFixtures::state($this->slot)[0])->toBe('held');
    Event::assertNotDispatched(BookingConfirmed::class);
});

it('paid after the consult should have begun: everything is owed back, and a time still held is let go', function (): void {
    $this->clock->set('2027-01-17 03:00:00');

    wp12a_twice($this->booking->id, ConfirmAnswer::TooLate);
    expect(BookingFixtures::state($this->booking->id)[0])->toBe('expired')->and(CalendarFixtures::state($this->slot)[0])->toBe('open');
});

it('paid for a person who was removed meanwhile: owed back, and nobody is told', function (): void {
    DB::table('persons')->where('id', $this->person->id)->update(['deleted_at' => '2027-01-15 06:01+00']);
    $told = DB::table('notifications')->count();

    wp12a_twice($this->booking->id, ConfirmAnswer::TooLate);
    expect(DB::table('notifications')->count())->toBe($told);
});

it('paid after the patient cancelled: owed back, and the time stays free', function (): void {
    CalendarFixtures::cancel($this->slot, $this->booking->id);

    wp12a_twice($this->booking->id, ConfirmAnswer::CancelledBefore);
    expect(BookingFixtures::state($this->booking->id))->toBe(['cancelled', 'hold_expired_paid', 'pending_payment'])
        ->and(CalendarFixtures::state($this->slot)[0])->toBe('open');
});

it('never opens a debt again that was decided for an earlier payment, settled or not', function (?string $settledAt): void {
    wp12a_pays($this->booking->id);
    CalendarFixtures::cancel($this->slot, $this->booking->id);
    $debt = ['refund_bp' => 5000, 'refund_reason' => 'patient_cancel', 'refund_decided_at' => '2027-01-15 06:02:00+00', 'refund_settled_at' => $settledAt];
    DB::table('bookings')->where('id', $this->booking->id)->update($debt);

    expect(wp12a_pays($this->booking->id))->toBe(ConfirmAnswer::Already)
        ->and((array) DB::table('bookings')->where('id', $this->booking->id)->first(['refund_bp', 'refund_reason']))->toBe(['refund_bp' => 5000, 'refund_reason' => 'patient_cancel']);
})->with(['owed' => [null], 'settled' => ['2027-01-15 06:03:00+00']]);

describe('the job that lets unpaid times go', function (): void {
    it('leaves a hold that still runs and a booking that is paid', function (): void {
        [$other, $person] = BookingFixtures::patient();
        app()->forgetScopedInstances();
        $paid = BookingFixtures::held($other, $person->id, $slot = BookingFixtures::slot($this->doctor, '2027-01-17 10:00'));
        wp12a_pays($paid->id);
        $this->clock->advance('9 minutes');
        app()->call([new ReleaseUnpaidBookingsJob, 'handle']);

        expect(BookingFixtures::state($this->booking->id)[0])->toBe('pending_payment')
            ->and(BookingFixtures::state($paid->id)[0])->toBe('confirmed')
            ->and([CalendarFixtures::state($this->slot)[0], CalendarFixtures::state($slot)[0]])->toBe(['held', 'booked']);
    });

    it('lets each go once and writes why', function (): void {
        wp12a_runs_out();
        app()->call([new ReleaseUnpaidBookingsJob, 'handle']);

        expect(DB::table('booking_status_history')->where('booking_id', $this->booking->id)->where('to_status', 'expired')->pluck('reason')->all())->toBe(['hold_ran_out']);
    });

    it('frees a held time that no booking names, and warns', function (): void {
        $lost = BookingFixtures::slot($this->doctor, '2027-01-17 11:00');
        CalendarFixtures::hold($lost);
        DB::table('slots')->where('id', $lost)->update(['hold_expires_at' => '2027-01-15 05:00:00+00']);
        Log::spy();
        app()->call([new ReleaseUnpaidBookingsJob, 'handle']);

        expect(CalendarFixtures::state($lost)[0])->toBe('open')->and(CalendarFixtures::state($this->slot)[0])->toBe('held');
        Log::shouldHaveReceived('warning')->once()->with('booking.held_slots_without_booking', ['slot_ids' => [$lost]]);
    });
});
