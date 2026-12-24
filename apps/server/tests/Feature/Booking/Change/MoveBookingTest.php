<?php

declare(strict_types=1);

use App\Core\Http\StaleWrite;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Booking\Actions\Booking\MoveBooking;
use App\Modules\Booking\Events\BookingMoved;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\BookingNotices;
use App\Modules\Booking\Support\BookingProblem;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\MyBookingFixtures;

uses(RefreshDatabase::class);

/*
 * A move keeps the booking and changes its time (plan-WP-12 decision 28): never two times, never none, everything a new booking
 * asks is asked again, and a late move does not wash away a late cancel.
 */

beforeEach(function (): void {
    // 12:00 on 15 January in Dhaka.
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    Event::fake([BookingMoved::class]);
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = CalendarFixtures::doctor();
    $this->from = BookingFixtures::slot($this->doctor, '2027-01-18 09:00');
    $this->to = BookingFixtures::slot($this->doctor, '2027-01-19 10:00');
    $this->booking = MyBookingFixtures::paid($this->user, $this->person->id, $this->from);
    $this->start = $this->booking->scheduled_start;
});

function wp12a_b_move(User $user, string $slotId, ?string $version = null): Booking
{
    app()->forgetScopedInstances();
    $booking = test()->booking;

    return app(MoveBooking::class)->handle($user, $booking->person_id, $booking->id, $slotId, $version ?? MyBookingFixtures::version($booking->id));
}

/** A move that is refused: its word, and nothing at all has changed. */
function wp12a_b_move_refused(Closure $move): string
{
    $before = MyBookingFixtures::picture();
    try {
        $move();
    } catch (BookingProblem|StaleWrite $no) {
        expect(MyBookingFixtures::picture())->toEqual($before);

        return $no instanceof BookingProblem ? $no->problem : 'stale_write';
    }
    throw new LogicException('the move went through');
}

it('changes the time and nothing else, frees the old time and tells both sides, once', function (): void {
    $kept = ['id', 'number', 'person_id', 'doctor_id', 'fee_taka', 'mode', 'rules', 'booked_by_user_id', 'refund_bp'];
    $before = $this->booking->only($kept);
    $consult = DB::table('consults')->where('booking_id', $this->booking->id)->first(['id', 'status']);
    $doctorLogin = User::query()->findOrFail(DB::table('doctors')->where('id', $this->doctor)->value('user_id'));

    $moved = wp12a_b_move($this->user, $this->to);

    expect($moved->only($kept))->toEqual($before)
        ->and([$moved->status, $moved->slot_id, $moved->scheduled_start->toIso8601ZuluString()])->toBe(['confirmed', $this->to, '2027-01-19T04:00:00Z'])
        ->and((array) DB::table('slots')->where('id', $this->from)->first(['status', 'booking_id', 'hold_expires_at']))->toBe(['status' => 'open', 'booking_id' => null, 'hold_expires_at' => null])
        ->and((array) DB::table('slots')->where('id', $this->to)->first(['status', 'booking_id', 'hold_expires_at']))->toBe(['status' => 'booked', 'booking_id' => $this->booking->id, 'hold_expires_at' => null])
        ->and(DB::table('consults')->where('booking_id', $this->booking->id)->first(['id', 'status']))->toEqual($consult)
        ->and((array) DB::table('booking_moves')->sole(['booking_id', 'from_start', 'to_start', 'moved_by', 'cause']))->toBe([
            'booking_id' => $this->booking->id, 'from_start' => '2027-01-18 03:00:00+00', 'to_start' => '2027-01-19 04:00:00+00', 'moved_by' => $this->user->id, 'cause' => 'patient',
        ])
        ->and(DB::table('booking_status_history')->where('booking_id', $this->booking->id)->orderBy('id')->pluck('to_status')->all())
        ->toEqualCanonicalizing(['pending_payment', 'confirmed', 'rescheduled', 'confirmed'])
        ->and(AccessFixtures::notices($this->user, BookingNotices::MOVED))->toBe(1)
        ->and(AccessFixtures::notices($doctorLogin, BookingNotices::FOR_DOCTOR_MOVED))->toBe(1)
        ->and(AccessFixtures::audits('booking.moved'))->toHaveCount(1);
    Event::assertDispatchedTimes(BookingMoved::class, 1);
});

it('counts a double press once', function (): void {
    $page = MyBookingFixtures::version($this->booking->id);
    wp12a_b_move($this->user, $this->to, $page);
    $after = MyBookingFixtures::picture();

    expect(wp12a_b_move($this->user, $this->to, $page)->slot_id)->toBe($this->to)->and(MyBookingFixtures::picture())->toEqual($after);
    Event::assertDispatchedTimes(BookingMoved::class, 1);
});

it('refuses an old page', function (): void {
    $page = MyBookingFixtures::version($this->booking->id);
    $caregiver = BookingFixtures::caregiver($this->person, ['bookings']);
    wp12a_b_move($caregiver, $this->to, $page);
    $other = BookingFixtures::slot($this->doctor, '2027-01-20 10:00');

    expect(wp12a_b_move_refused(fn () => wp12a_b_move($this->user, $other, $page)))->toBe('stale_write')
        // Somebody else took them to the same time: that is news, not their own double press.
        ->and(wp12a_b_move_refused(fn () => wp12a_b_move($this->user, $this->to, $page)))->toBe('stale_write');
});

it('goes until the hour the booking was sold with, to the second', function (string $before, ?string $refused): void {
    app(SettingsService::class)->asSystem()->set('booking.reschedule_min_hours', 1, SettingScope::global(), 'Test');
    $this->clock->set($this->start->sub($before));

    $refused === null
        ? expect(wp12a_b_move($this->user, $this->to)->slot_id)->toBe($this->to)
        : expect(wp12a_b_move_refused(fn () => wp12a_b_move($this->user, $this->to)))->toBe($refused);
})->with([
    'exactly 6 hours' => ['6 hours', null],
    'a second less' => ['5 hours 59 minutes 59 seconds', 'too_late_to_move'],
    'the start' => ['0 seconds', 'too_late_to_move'],
]);

it('goes twice and not a third time, whoever moves it', function (): void {
    $more = [BookingFixtures::slot($this->doctor, '2027-01-20 10:00'), BookingFixtures::slot($this->doctor, '2027-01-21 10:00')];
    wp12a_b_move(BookingFixtures::caregiver($this->person, ['bookings']), $this->to);
    wp12a_b_move($this->user, $more[0]);

    expect(wp12a_b_move_refused(fn () => wp12a_b_move($this->user, $more[1])))->toBe('no_moves_left');
});

it('takes only a free time of the same doctor, of the same type and the same field', function (Closure $slot): void {
    $slotId = $slot($this);

    expect(wp12a_b_move_refused(fn () => wp12a_b_move($this->user, $slotId)))->toBe('slot_taken');
})->with([
    'another doctor' => [fn (): string => BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-19 10:00')],
    'audio only' => [fn (object $test): string => BookingFixtures::slot($test->doctor, '2027-01-19 12:00', modes: '{audio}')],
    'another field of the doctor, at another price' => [function (object $test): string {
        $slotId = BookingFixtures::slot($test->doctor, '2027-01-19 12:00');
        DB::table('doctor_specialities')->insert(['doctor_id' => $test->doctor, 'speciality_id' => $other = CalendarFixtures::speciality(), 'is_primary' => false]);
        DB::table('slots')->where('id', $slotId)->update(['speciality_id' => $other]);

        return $slotId;
    }],
    'held by somebody' => [function (object $test): string {
        CalendarFixtures::hold($test->to);

        return $test->to;
    }],
    'its own time' => [fn (object $test): string => $test->from],
    'a time that has passed' => [fn (object $test): string => BookingFixtures::slot($test->doctor, '2027-01-15 11:00')],
    'too far ahead' => [fn (object $test): string => BookingFixtures::slot($test->doctor, '2028-01-19 10:00')],
    'no time at all' => [fn (): string => (string) Str::uuid7()],
]);

it('refuses when the doctor has left the list', function (): void {
    DB::table('doctors')->where('id', $this->doctor)->update(['is_bookable' => false]);

    expect(wp12a_b_move_refused(fn () => wp12a_b_move($this->user, $this->to)))->toBe('slot_taken');
});

it('refuses a time that overlaps another consult of the person, and takes the one right after its own', function (): void {
    $next = BookingFixtures::slot($this->doctor, '2027-01-18 09:30');
    $elsewhere = BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-19 10:15');
    MyBookingFixtures::paid($this->user, $this->person->id, $elsewhere);

    expect(wp12a_b_move_refused(fn () => wp12a_b_move($this->user, $this->to)))->toBe('time_clash')
        ->and(wp12a_b_move($this->user, $next)->slot_id)->toBe($next);
});

it('refuses what is not a paid booking to come', function (string $status, string $word): void {
    DB::table('bookings')->where('id', $this->booking->id)->update(['status' => $status]);

    expect(wp12a_b_move_refused(fn () => wp12a_b_move($this->user, $this->to)))->toBe($word);
})->with([
    ['pending_payment', 'not_open_any_more'], ['in_call', 'not_open_any_more'], ['completed', 'not_open_any_more'], ['cancelled', 'not_open_any_more'], ['no_show_patient', 'not_open_any_more'],
]);

describe('while the doctor cannot come', function (): void {
    beforeEach(function (): void {
        CalendarFixtures::exception($this->doctor, 'leave', '2027-01-18 08:00', '2027-01-18 12:00');
        DB::table('slots')->where('id', $this->from)->update(['release_to' => 'blocked']);
        DB::table('bookings')->where('id', $this->booking->id)->update([
            'doctor_out_since' => now(), 'doctor_out_called_at' => now(), 'doctor_out_called_by' => $this->user->id,
        ]);
    });

    it('goes to the last minute, does not count, and the marks go', function (): void {
        $this->clock->set($this->start->subMinute());
        DB::table('booking_moves')->insert(array_map(fn (int $day): array => [
            'booking_id' => $this->booking->id, 'from_start' => "2027-01-0{$day} 10:00+00", 'to_start' => $this->start, 'moved_by' => $this->user->id, 'cause' => 'patient', 'moved_at' => '2027-01-01 10:00+00',
        ], [7, 8]));

        $moved = wp12a_b_move($this->user, $this->to);

        expect([$moved->slot_id, $moved->doctor_out_since, $moved->doctor_out_called_at, $moved->doctor_out_called_by])->toBe([$this->to, null, null, null])
            ->and(DB::table('booking_moves')->where('cause', 'doctor_out')->count())->toBe(1)
            // The database makes of "open" what the time must be by now.
            ->and(CalendarFixtures::state($this->from)[0])->toBe('blocked');
        // The new time is a day away and the move was not theirs: everything comes back.
        $this->clock->set($moved->scheduled_start->subHours(24));
        MyBookingFixtures::cancel($this->user, $this->booking->id, 10000);
        expect(MyBookingFixtures::debt($this->booking->id)[0])->toBe(10000);
    });

    it('is over with the start', function (): void {
        $this->clock->set($this->start);

        expect(wp12a_b_move_refused(fn () => wp12a_b_move($this->user, $this->to)))->toBe('too_late_to_move');
    });
});

it('does not wash away a late cancel', function (): void {
    // Seven hours before: too late for everything, early enough to move.
    $this->clock->set($this->start->subHours(7));
    wp12a_b_move($this->user, $slot = BookingFixtures::slot($this->doctor, '2027-01-25 10:00'));

    expect($slot)->toBe($this->booking->refresh()->slot_id);
    MyBookingFixtures::cancel($this->user, $this->booking->id, 5000);
    expect(MyBookingFixtures::debt($this->booking->id))->toBe([5000, 'patient_cancel', null]);
});

describe('who may not', function (): void {
    it('does not exist for a stranger, a reader, a caregiver without the scope, or somebody it is hidden from', function (Closure $who): void {
        $viewer = $who($this);
        $before = MyBookingFixtures::picture();

        expect(fn () => wp12a_b_move($viewer, $this->to))->toThrow(NotFoundHttpException::class)->and(MyBookingFixtures::picture())->toEqual($before);
    })->with([
        'a stranger' => [fn (): User => BookingFixtures::signedUp()[0]],
        'a reader' => [fn (object $test): User => MyBookingFixtures::reader($test->person)],
        'a caregiver without the scope' => [fn (object $test): User => BookingFixtures::caregiver($test->person, ['payments'])],
        'a caregiver it is hidden from' => [function (object $test): User {
            $caregiver = BookingFixtures::caregiver($test->person, ['bookings']);
            MyBookingFixtures::hide($test->booking, $caregiver);

            return $caregiver;
        }],
    ]);

    it('refuses a login that was signed out meanwhile, and a person on the way to deletion', function (): void {
        DB::table('users')->where('id', $this->user->id)->update(['status' => 'locked']);
        $before = MyBookingFixtures::picture();
        expect(fn () => wp12a_b_move($this->user, $this->to))->toThrow(AuthenticationException::class)->and(MyBookingFixtures::picture())->toEqual($before);

        DB::table('users')->where('id', $this->user->id)->update(['status' => 'active']);
        DB::table('persons')->where('id', $this->person->id)->update(['deleted_at' => now()]);
        expect(fn () => wp12a_b_move($this->user, $this->to))->toThrow(NotFoundHttpException::class);
    });
});
