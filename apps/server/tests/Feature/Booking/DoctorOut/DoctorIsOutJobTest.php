<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Booking\Events\BookingCancelled;
use App\Modules\Booking\Jobs\TellPatientsDoctorIsOutJob;
use App\Modules\Booking\Listeners\LookForClash;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\BookingNotices;
use App\Modules\Doctors\Events\DoctorScheduleClashFound;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\MyBookingFixtures;

uses(RefreshDatabase::class);

/*
 * "Your doctor cannot come" (plan-WP-12 decision 31): the cause decides and never the mark of the reconcile; the patient's side and the
 * office are told once; the mark goes away when the doctor can come after all; nobody who answers by the start gets everything back.
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    Event::fake([BookingCancelled::class]);
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->office = AccessFixtures::staff();
    $this->doctor = CalendarFixtures::doctor();
    $this->slot = BookingFixtures::slot($this->doctor, '2027-01-18 09:00');
    $this->booking = MyBookingFixtures::paid($this->user, $this->person->id, $this->slot);
    $this->told = fn (): array => [AccessFixtures::notices($this->user, BookingNotices::DOCTOR_CANNOT_COME), AccessFixtures::notices($this->office, BookingNotices::FOR_OFFICE_DOCTOR_OUT)];
});

/** @param  list<string>|null  $slotIds */
function wp12a_b_look(?array $slotIds = null): void
{
    app()->forgetScopedInstances();
    app()->call([new TellPatientsDoctorIsOutJob($slotIds), 'handle']);
}

/** What the reconcile of the Doctors module leaves on a taken time that no longer fits the plan, whatever the cause. */
function wp12a_b_unkept(string $releaseTo = 'blocked'): void
{
    DB::table('slots')->where('id', test()->slot)->update(['release_to' => $releaseTo]);
}

function wp12a_b_leave(): string
{
    wp12a_b_unkept();

    return CalendarFixtures::exception(test()->doctor, 'leave', '2027-01-18 08:00', '2027-01-18 12:00');
}

it('marks the booking and tells the patient and the office, once', function (Closure $cause): void {
    wp12a_b_unkept();
    $cause($this->doctor);
    wp12a_b_look();
    $this->clock->advance('5 minutes');
    wp12a_b_look();

    expect($this->booking->refresh()->doctor_out_since?->toIso8601ZuluString())->toBe('2027-01-15T06:00:00Z')
        ->and($this->booking->status)->toBe('confirmed')
        ->and(($this->told)())->toBe([1, 1])
        ->and(AccessFixtures::audits('booking.doctor_out'))->toHaveCount(1);
})->with([
    'suspended' => [fn (string $id): int => DB::table('doctors')->where('id', $id)->update(['status' => 'suspended', 'is_bookable' => false])],
    'left' => [fn (string $id): int => DB::table('doctors')->where('id', $id)->update(['status' => 'left', 'is_bookable' => false])],
    'the registration ends before that day' => [fn (string $id): int => DB::table('doctor_credentials')->where('doctor_id', $id)->update(['expires_on' => '2027-01-17'])],
    'a leave' => [fn (string $id): string => CalendarFixtures::exception($id, 'leave', '2027-01-18 08:00', '2027-01-18 12:00')],
    'a block by the staff' => [fn (string $id): string => CalendarFixtures::exception($id, 'blocked', '2027-01-18 08:00', '2027-01-18 12:00')],
]);

it('tells nobody when the consult still stands', function (Closure $cause): void {
    wp12a_b_unkept();
    $cause($this->doctor);
    wp12a_b_look();
    wp12a_b_look([$this->slot]);

    expect($this->booking->refresh()->doctor_out_since)->toBeNull()->and(($this->told)())->toBe([0, 0]);
})->with([
    'the plan was edited' => [fn (): null => null],
    'hidden from the list' => [fn (string $id): int => DB::table('doctors')->where('id', $id)->update(['is_bookable' => false])],
    'the first audio price of the field' => [fn (string $id): string => CalendarFixtures::fee(CalendarFixtures::primary($id), 'audio', ['valid_from' => '2027-01-15 05:00+00', 'fee_taka' => 600, 'booking_kind' => 'follow_up'])],
    'a locked login' => [fn (string $id): int => DB::table('users')->where('id', DB::table('doctors')->where('id', $id)->value('user_id'))->update(['status' => 'locked'])],
]);

it('tells nobody about a time that is only held: nothing was paid', function (): void {
    DB::table('bookings')->where('id', $this->booking->id)->update(['status' => 'pending_payment', 'pay_by' => '2027-01-15 06:09+00']);
    wp12a_b_leave();
    wp12a_b_look();

    expect($this->booking->refresh()->doctor_out_since)->toBeNull()->and(($this->told)())->toBe([0, 0]);
});

it('takes the mark away when the doctor can come after all, keeps who called, and starts anew the next time', function (): void {
    $leave = wp12a_b_leave();
    wp12a_b_look();
    DB::table('bookings')->where('id', $this->booking->id)->update(['doctor_out_called_at' => now(), 'doctor_out_called_by' => $this->office->id]);
    DB::table('schedule_exceptions')->where('id', $leave)->delete();
    wp12a_b_unkept('open');
    wp12a_b_look();

    // Still on the call list as "stands again", so the office can call once more.
    expect($this->booking->refresh()->doctor_out_since)->toBeNull()
        ->and($this->booking->doctor_out_called_by)->toBe($this->office->id)
        ->and(($this->told)())->toBe([1, 1]);

    $this->clock->advance('1 hour');
    wp12a_b_leave();
    wp12a_b_look();
    expect($this->booking->refresh()->doctor_out_since?->toIso8601ZuluString())->toBe('2027-01-15T07:00:00Z')
        ->and([$this->booking->doctor_out_called_at, $this->booking->doctor_out_called_by])->toBe([null, null])
        ->and(($this->told)())->toBe([2, 2]);
});

it('ends it at its start with everything back when nobody answered', function (): void {
    wp12a_b_leave();
    wp12a_b_look();
    $this->clock->set($this->booking->scheduled_start->subSecond());
    wp12a_b_look();
    expect($this->booking->refresh()->status)->toBe('confirmed');

    $this->clock->set($this->booking->scheduled_start);
    wp12a_b_look();
    wp12a_b_look();

    expect(BookingFixtures::state($this->booking->id))->toBe(['cancelled', 'doctor_unavailable', 'cancelled'])
        ->and(MyBookingFixtures::debt($this->booking->id))->toBe([10000, 'doctor_unavailable', null])
        ->and(AccessFixtures::notices($this->user, BookingNotices::CANCELLED))->toBe(1);
    Event::assertDispatchedTimes(BookingCancelled::class, 1);
});

it('also ends a consult whose doctor fell out in the last minutes, with one notice and not two', function (): void {
    $this->clock->set($this->booking->scheduled_start->subMinutes(2));
    wp12a_b_leave();
    $this->clock->set($this->booking->scheduled_start->addMinutes(2));
    wp12a_b_look();

    expect(MyBookingFixtures::debt($this->booking->id))->toBe([10000, 'doctor_unavailable', null])
        ->and(($this->told)()[0])->toBe(0)
        ->and(AccessFixtures::notices($this->user, BookingNotices::CANCELLED))->toBe(1);
});

it('never ends a consult of the past because the doctor falls out later', function (): void {
    $this->clock->set($this->booking->scheduled_start->addHours(20));
    DB::table('doctors')->where('id', $this->doctor)->update(['status' => 'suspended', 'is_bookable' => false]);
    wp12a_b_unkept();
    wp12a_b_look();

    expect($this->booking->refresh()->status)->toBe('confirmed')->and($this->booking->refund_bp)->toBeNull();
});

it('goes on with the others when one booking fails', function (): void {
    [$other, $person] = BookingFixtures::signedUp();
    $second = MyBookingFixtures::paid($other, $person->id, $later = BookingFixtures::slot($this->doctor, '2027-01-18 10:00'));
    wp12a_b_leave();
    DB::table('slots')->where('id', $later)->update(['release_to' => 'blocked']);
    // The first of the two breaks on its write.
    Booking::saving(function (Booking $booking): void {
        if ($booking->id === test()->booking->id) {
            throw new RuntimeException('broken row');
        }
    });
    wp12a_b_look();

    expect($this->booking->refresh()->doctor_out_since)->toBeNull()->and($second->refresh()->doctor_out_since)->not->toBeNull();
});

it('looks at once when the Doctors module says that times cannot be kept', function (): void {
    Queue::fake();
    app(LookForClash::class)->handle(new DoctorScheduleClashFound($this->doctor, 'leave', [$this->slot]));
    Queue::assertPushed(TellPatientsDoctorIsOutJob::class, fn (TellPatientsDoctorIsOutJob $job): bool => $job->slotIds === [$this->slot]);

    wp12a_b_leave();
    wp12a_b_look([$this->slot]);
    expect(($this->told)())->toBe([1, 1]);
});

it('tells the caregiver of today, and nobody whose access has ended or from whom it is hidden', function (): void {
    [$now, $ended, $hidden] = [BookingFixtures::caregiver($this->person, ['bookings']), BookingFixtures::caregiver($this->person, ['bookings']), BookingFixtures::caregiver($this->person, ['bookings'])];
    DB::table('access_grants')->where('grantee_id', $ended->id)->update(['revoked_at' => now(), 'revoked_by' => $this->user->id]);
    MyBookingFixtures::hide($this->booking, $hidden);
    wp12a_b_leave();
    wp12a_b_look();
    $told = fn (User $user): int => AccessFixtures::notices($user, BookingNotices::DOCTOR_CANNOT_COME);

    expect([$told($now), $told($ended), $told($hidden)])->toBe([1, 0, 0]);
});
