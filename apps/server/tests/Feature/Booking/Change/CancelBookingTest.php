<?php

declare(strict_types=1);

use App\Core\Http\StaleWrite;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Booking\Actions\Booking\CancelBooking;
use App\Modules\Booking\Actions\Booking\ConfirmBooking;
use App\Modules\Booking\Enums\ConfirmAnswer;
use App\Modules\Booking\Events\BookingCancelled;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\BookingMove;
use App\Modules\Booking\Support\BookingNotices;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Booking\Support\CancelBy;
use App\Modules\Booking\Support\PaidBy;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\MyBookingFixtures;

uses(RefreshDatabase::class);

/*
 * The one way a booking is cancelled (plan-WP-12 decisions 29 to 31, CR-36): what comes back is what the rules of the day of the
 * booking give, it is written in the same transaction, once, and nobody gets less than the page showed them.
 */

beforeEach(function (): void {
    // 12:00 on 15 January in Dhaka.
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    Event::fake([BookingCancelled::class]);
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = CalendarFixtures::doctor();
    $this->slot = BookingFixtures::slot($this->doctor, '2027-01-18 09:00');
    $this->booking = MyBookingFixtures::paid($this->user, $this->person->id, $this->slot);
    $this->start = $this->booking->scheduled_start;
});

/** A cancel that is refused: its word, and nothing at all has changed. */
function wp12a_b_cancel_refused(Closure $cancel): string
{
    $before = MyBookingFixtures::picture();
    try {
        $cancel();
    } catch (BookingProblem $no) {
        expect(MyBookingFixtures::picture())->toEqual($before);

        return $no->problem;
    } catch (StaleWrite) {
        expect(MyBookingFixtures::picture())->toEqual($before);

        return 'stale_write';
    }
    throw new LogicException('the cancel went through');
}

function wp12a_b_office(string $bookingId, bool $giveAll, ?int $shown): Booking
{
    app()->forgetScopedInstances();

    return app(CancelBooking::class)->handle($bookingId, CancelBy::office(AccessFixtures::staff(), $giveAll, $shown, 'The patient asked by phone', MyBookingFixtures::version($bookingId)));
}

function wp12a_b_system(string $bookingId): Booking
{
    app()->forgetScopedInstances();

    return app(CancelBooking::class)->handle($bookingId, CancelBy::doctorOut());
}

describe('what comes back', function (): void {
    it('goes by the hours before the start, to the second', function (string $before, int $bp): void {
        // Today's settings are no longer those the booking was sold with.
        $settings = app(SettingsService::class)->asSystem();
        $settings->set('refunds.patient_cancel_late_bp', 1000, SettingScope::global(), 'Test');
        $settings->set('refunds.patient_cancel_full_hours', 48, SettingScope::global(), 'Test');
        $this->clock->set($this->start->sub($before));

        $cancelled = MyBookingFixtures::cancel($this->user, $this->booking->id, $bp);

        expect($cancelled->status)->toBe('cancelled')
            ->and(MyBookingFixtures::debt($this->booking->id))->toBe([$bp, 'patient_cancel', null]);
    })->with([
        'three days' => ['68 hours', 10000],
        'exactly 24 hours' => ['24 hours', 10000],
        'a second less than 24 hours' => ['23 hours 59 minutes 59 seconds', 5000],
        'exactly 6 hours' => ['6 hours', 5000],
        'a second less than 6 hours' => ['5 hours 59 minutes 59 seconds', 0],
        'the last second' => ['1 second', 0],
    ]);

    it('never gives more than the late share after a late move by the patient, and forgets a move for the doctor', function (string $cause, int $bp): void {
        BookingMove::query()->create([
            'booking_id' => $this->booking->id, 'from_start' => '2027-01-15 12:00:00+00', 'to_start' => $this->start, 'moved_by' => $this->user->id,
            'cause' => $cause, 'moved_at' => '2027-01-15 05:00:00+00',
        ]);

        if ($bp < 10000) {
            expect(wp12a_b_cancel_refused(fn () => MyBookingFixtures::cancel($this->user, $this->booking->id, 10000)))->toBe('share_changed');
        }
        MyBookingFixtures::cancel($this->user, $this->booking->id, $bp);
        expect(MyBookingFixtures::debt($this->booking->id)[0])->toBe($bp);
    })->with(['by the patient' => ['patient', 5000], 'because the doctor could not come' => ['doctor_out', 10000]]);

    it('is everything while the doctor cannot come, also in the minutes before anybody was told', function (): void {
        $this->clock->set($this->start->subHour());
        CalendarFixtures::exception($this->doctor, 'leave', '2027-01-18 08:00', '2027-01-18 12:00');
        DB::table('slots')->where('id', $this->slot)->update(['release_to' => 'blocked']);

        // The page was opened before the leave: it said "nothing comes back".
        MyBookingFixtures::cancel($this->user, $this->booking->id, 0);

        expect(MyBookingFixtures::debt($this->booking->id))->toBe([10000, 'doctor_unavailable', null])
            // The database makes of "open" what the time must be by now.
            ->and(CalendarFixtures::state($this->slot))->toBe(['blocked', 'blocked']);
    });

    it('refuses when it is less than the page showed, or when the page showed none', function (?int $shown): void {
        $this->clock->set($this->start->subHours(10));

        expect(wp12a_b_cancel_refused(fn () => MyBookingFixtures::cancel($this->user, $this->booking->id, $shown)))->toBe('share_changed');
    })->with(['everything was shown' => [10000], 'nothing was said' => [null]]);

    it('writes no debt for a consult that cost nothing', function (): void {
        DB::table('bookings')->where('id', $this->booking->id)->update(['fee_taka' => 0]);
        MyBookingFixtures::cancel($this->user, $this->booking->id, 10000);

        expect(MyBookingFixtures::debt($this->booking->id))->toBe([null, null, null])
            ->and(BookingFixtures::state($this->booking->id))->toBe(['cancelled', null, 'cancelled']);
    });
});

describe('where the money goes', function (): void {
    it('keeps what the patient chose', function (?string $to): void {
        MyBookingFixtures::cancel($this->user, $this->booking->id, 10000, $to);

        expect(MyBookingFixtures::debt($this->booking->id))->toBe([10000, 'patient_cancel', $to]);
    })->with([['original_method'], ['wallet'], [null]]);

    it('refuses a choice nobody was asked for', function (Closure $given, ?int $shown): void {
        $given($this);
        $before = MyBookingFixtures::picture();

        expect(fn () => MyBookingFixtures::cancel($this->user, $this->booking->id, $shown, 'wallet'))->toThrow(ValidationException::class)
            ->and(MyBookingFixtures::picture())->toEqual($before);
    })->with([
        'nothing comes back' => [fn (object $test) => $test->clock->set($test->start->subHour()), 0],
        'the setting takes the choice away' => [fn () => app(SettingsService::class)->asSystem()->set('refunds.destination', 'original_method', SettingScope::global(), 'Test'), 10000],
    ]);
});

describe('what a cancel does', function (): void {
    it('frees the time, ends the consult and tells both sides, once', function (): void {
        $doctorLogin = User::query()->findOrFail(DB::table('doctors')->where('id', $this->doctor)->value('user_id'));
        $done = MyBookingFixtures::cancel($this->user, $this->booking->id, 10000);

        expect($done->only(['status', 'cancelled_by', 'cancel_reason']))->toBe(['status' => 'cancelled', 'cancelled_by' => $this->user->id, 'cancel_reason' => null])
            ->and($done->cancelled_at->equalTo($this->clock->now()))->toBeTrue()
            ->and((array) DB::table('slots')->where('id', $this->slot)->first(['status', 'booking_id', 'hold_expires_at']))
            ->toBe(['status' => 'open', 'booking_id' => null, 'hold_expires_at' => null])
            ->and(BookingFixtures::state($this->booking->id))->toBe(['cancelled', 'patient_cancel', 'cancelled'])
            ->and((array) DB::table('booking_status_history')->where('booking_id', $this->booking->id)->where('to_status', 'cancelled')->sole(['from_status', 'changed_by', 'reason']))
            ->toBe(['from_status' => 'confirmed', 'changed_by' => $this->user->id, 'reason' => 'patient_cancel'])
            ->and(AccessFixtures::notices($this->user, BookingNotices::CANCELLED))->toBe(1)
            ->and(AccessFixtures::notices($doctorLogin, BookingNotices::FOR_DOCTOR_CANCELLED))->toBe(1)
            ->and(AccessFixtures::audits('booking.cancelled'))->toHaveCount(1);
        Event::assertDispatchedTimes(BookingCancelled::class, 1);
    });

    it('counts a double press once: the second hears that it is done', function (): void {
        $page = MyBookingFixtures::version($this->booking->id);
        MyBookingFixtures::cancel($this->user, $this->booking->id, 10000, 'wallet', $page);
        $after = MyBookingFixtures::picture();

        // The clock has gone on, and the money is settled already: nothing of that changes the answer.
        $this->clock->set($this->start->addDay());
        expect(MyBookingFixtures::cancel($this->user, $this->booking->id, 10000, 'wallet', $page)->status)->toBe('cancelled')
            ->and(MyBookingFixtures::picture())->toEqual($after);
        Event::assertDispatchedTimes(BookingCancelled::class, 1);
    });

    it('tells everybody else that it is over', function (): void {
        $page = MyBookingFixtures::version($this->booking->id);
        $caregiver = BookingFixtures::caregiver($this->person, ['bookings']);
        MyBookingFixtures::cancel($this->user, $this->booking->id, 10000);

        expect(wp12a_b_cancel_refused(fn () => MyBookingFixtures::cancel($caregiver, $this->booking->id, 10000, null, $page)))->toBe('stale_write')
            ->and(wp12a_b_cancel_refused(fn () => MyBookingFixtures::cancel($caregiver, $this->booking->id, 10000)))->toBe('not_open_any_more');
    });

    it('lets an unpaid time go: nothing is owed, nobody is told, and a payment that comes later goes back', function (): void {
        $held = BookingFixtures::held($this->user, $this->person->id, $slot = BookingFixtures::slot($this->doctor, '2027-01-19 09:00'));
        $told = DB::table('notifications')->count();
        expect(wp12a_b_cancel_refused(fn () => MyBookingFixtures::cancel($this->user, $held->id, 10000)))->toBe('share_changed');

        MyBookingFixtures::cancel($this->user, $held->id, null);

        expect(BookingFixtures::state($held->id))->toBe(['cancelled', null, 'cancelled'])
            ->and(MyBookingFixtures::debt($held->id))->toBe([null, null, null])
            ->and(CalendarFixtures::state($slot)[0])->toBe('open')
            ->and(DB::table('notifications')->count())->toBe($told);
        Event::assertNotDispatched(BookingCancelled::class);
        app()->forgetScopedInstances();
        expect(app(ConfirmBooking::class)->handle($held->id, PaidBy::checkout('late')))->toBe(ConfirmAnswer::CancelledBefore)
            ->and(MyBookingFixtures::debt($held->id))->toBe([10000, 'hold_expired_paid', null]);
    });
});

describe('when it is refused', function (): void {
    it('refuses from the start of the consult on', function (): void {
        $this->clock->set($this->start);

        expect(wp12a_b_cancel_refused(fn () => MyBookingFixtures::cancel($this->user, $this->booking->id, 0)))->toBe('too_late_to_cancel');
    });

    it('refuses an old page', function (): void {
        $page = MyBookingFixtures::version($this->booking->id);
        DB::table('bookings')->where('id', $this->booking->id)->update(['doctor_out_since' => now()]);

        expect(wp12a_b_cancel_refused(fn () => MyBookingFixtures::cancel($this->user, $this->booking->id, 10000, null, $page)))->toBe('stale_write');
    });

    it('says that it is paid, and not only that the page is old, when "let this time go" crossed the payment', function (): void {
        $page = MyBookingFixtures::version($this->booking->id);
        DB::table('bookings')->where('id', $this->booking->id)->update(['updated_at' => '2027-01-15 06:00:09+00']);
        $cancel = fn (?int $shown, ?string $version = null) => fn () => MyBookingFixtures::cancel($this->user, $this->booking->id, $shown, null, $version ?? $page);

        expect(wp12a_b_cancel_refused($cancel(null)))->toBe('share_changed')
            // Everybody else hears what they heard: a page that showed a share, a request that names no version, and the office.
            ->and(wp12a_b_cancel_refused($cancel(10000)))->toBe('stale_write')
            ->and(wp12a_b_cancel_refused($cancel(null, '')))->toBe('stale_write')
            ->and(wp12a_b_cancel_refused(fn () => app(CancelBooking::class)->handle($this->booking->id, CancelBy::office(AccessFixtures::staff(), false, null, 'The patient asked by phone', $page))))->toBe('stale_write');

        // From the start on there is nothing to cancel, and what is over is over.
        $this->clock->set($this->start);
        expect(wp12a_b_cancel_refused($cancel(null)))->toBe('stale_write')
            ->and(wp12a_b_cancel_refused($cancel(null, MyBookingFixtures::version($this->booking->id))))->toBe('too_late_to_cancel');
        DB::table('bookings')->where('id', $this->booking->id)->update(['status' => 'completed']);
        expect(wp12a_b_cancel_refused($cancel(null)))->toBe('stale_write');
    });

    it('refuses a booking that is over or in the call', function (string $status): void {
        DB::table('bookings')->where('id', $this->booking->id)->update(['status' => $status]);

        expect(wp12a_b_cancel_refused(fn () => MyBookingFixtures::cancel($this->user, $this->booking->id, 10000)))->toBe('not_open_any_more')
            ->and(wp12a_b_cancel_refused(fn () => wp12a_b_office($this->booking->id, true, null)))->toBe('not_open_any_more');
    })->with(['in_call', 'completed', 'no_show_patient', 'no_show_doctor']);

    it('does not exist for a stranger, a reader, an ended caregiver, or somebody it is hidden from', function (Closure $who): void {
        $viewer = $who($this);
        $before = MyBookingFixtures::picture();

        expect(fn () => MyBookingFixtures::cancel($viewer, $this->booking->id, 10000))->toThrow(NotFoundHttpException::class)
            ->and(MyBookingFixtures::picture())->toEqual($before);
    })->with([
        'a stranger' => [fn (): User => BookingFixtures::signedUp()[0]],
        'a reader' => [fn (object $test): User => MyBookingFixtures::reader($test->person)],
        'a caregiver without the scope' => [fn (object $test): User => BookingFixtures::caregiver($test->person, ['payments', 'act_for'])],
        'a caregiver whose access has ended' => [function (object $test): User {
            $caregiver = BookingFixtures::caregiver($test->person, ['bookings']);
            DB::table('access_grants')->where('grantee_id', $caregiver->id)->update(['revoked_at' => now()]);

            return $caregiver;
        }],
        'a caregiver it is hidden from' => [function (object $test): User {
            $caregiver = BookingFixtures::caregiver($test->person, ['bookings']);
            MyBookingFixtures::hide($test->booking, $caregiver);

            return $caregiver;
        }],
    ]);
});

it('cancels nothing in the name of a login that was locked or signed out meanwhile', function (string $who): void {
    $login = $who === 'the office' ? AccessFixtures::staff() : $this->user;
    $by = $who === 'the office'
        ? CancelBy::office($login, false, 10000, 'The patient asked by phone', MyBookingFixtures::version($this->booking->id))
        : CancelBy::side($login, 10000, null, MyBookingFixtures::version($this->booking->id));
    DB::table('users')->where('id', $login->id)->update(['status' => 'locked']);
    $before = MyBookingFixtures::picture();
    app()->forgetScopedInstances();

    expect(fn () => app(CancelBooking::class)->handle($this->booking->id, $by))->toThrow(AuthenticationException::class)
        ->and(MyBookingFixtures::picture())->toEqual($before);
})->with(['the patient', 'the office']);

describe('the office', function (): void {
    it('gives what the rule gives now, or everything, and keeps its reason to itself', function (bool $all, ?int $shown, int $bp): void {
        $this->clock->set($this->start->subHours(10));
        $done = wp12a_b_office($this->booking->id, $all, $shown);

        expect(MyBookingFixtures::debt($this->booking->id))->toBe([$bp, 'office_cancel', null])
            ->and($done->cancel_reason)->toBe('The patient asked by phone')
            ->and(AccessFixtures::notices($this->user, BookingNotices::CANCELLED))->toBe(1)
            ->and(DB::table('booking_status_history')->where('to_status', 'cancelled')->value('reason'))->toBe('office_cancel')
            // The log keeps a hash of the words, never the words.
            ->and(implode(' ', (array) DB::table('audit_logs')->where('action', 'booking.cancelled')->sole(['before', 'after', 'reason'])))->toContain('"cancel_reason":')->not->toContain('asked by phone');
    })->with(['the rule' => [false, 5000, 5000], 'everything' => [true, null, 10000]]);

    it('may end a consult that has begun and that nobody closed', function (): void {
        $this->clock->set($this->start->addHour());

        expect(wp12a_b_office($this->booking->id, false, 0)->status)->toBe('cancelled')
            ->and(MyBookingFixtures::debt($this->booking->id))->toBe([0, 'office_cancel', null]);
    });

    it('is refused when the rule gives less than the page showed', function (): void {
        $this->clock->set($this->start->subHours(10));

        expect(wp12a_b_cancel_refused(fn () => wp12a_b_office($this->booking->id, false, 10000)))->toBe('share_changed');
    });
});

describe('nobody answered until the start', function (): void {
    beforeEach(function (): void {
        CalendarFixtures::exception($this->doctor, 'leave', '2027-01-18 08:00', '2027-01-18 12:00');
        DB::table('bookings')->where('id', $this->booking->id)->update(['doctor_out_since' => now()]);
    });

    it('ends it at the start with everything back', function (): void {
        expect(wp12a_b_cancel_refused(fn () => wp12a_b_system($this->booking->id)))->toBe('not_open_any_more');
        $this->clock->set($this->start);

        expect(wp12a_b_system($this->booking->id)->cancelled_by)->toBeNull()
            ->and(MyBookingFixtures::debt($this->booking->id))->toBe([10000, 'doctor_unavailable', null])
            ->and(wp12a_b_cancel_refused(fn () => wp12a_b_system($this->booking->id)))->toBe('not_open_any_more');
    });

    it('leaves it alone when the doctor can come after all, or when nobody was ever told', function (Closure $change): void {
        $change($this);
        $this->clock->set($this->start);

        expect(wp12a_b_cancel_refused(fn () => wp12a_b_system($this->booking->id)))->toBe('not_open_any_more');
    })->with([
        'the leave is off' => [fn () => DB::table('schedule_exceptions')->delete()],
        // A doctor who is suspended tomorrow came to the consult of today.
        'never told' => [fn (object $test) => DB::table('bookings')->where('id', $test->booking->id)->update(['doctor_out_since' => null])],
    ]);
});
