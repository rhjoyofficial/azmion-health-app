<?php

declare(strict_types=1);

use App\Core\Http\StaleWrite;
use App\Models\User;
use App\Modules\Accounts\Models\ConsentRecord;
use App\Modules\Booking\Actions\Booking\GiveBookingConsent;
use App\Modules\Booking\Events\BookingMoved;
use App\Modules\Booking\Jobs\TellPatientsDoctorIsOutJob;
use App\Modules\Booking\Support\BookingNotices;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Booking\Support\ConsentHolds;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\DoctorOutFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\PassMoneyStandIn;

uses(RefreshDatabase::class);

/*
 * The doctor cannot come (plan-WP-19 decisions 12 to 19): cancel, another doctor at the same time, another time. The time is never sold
 * again, the patient loses nothing, and the reason is read by nobody who does not need it.
 */

beforeEach(function (): void {
    // 12:00 on 15 January in Dhaka; the consult is on the 18th at 09:00.
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    Queue::fake();
    $this->money = PassMoneyStandIn::bind();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->office = AccessFixtures::staff();
    $this->doctor = CalendarFixtures::doctor();
    $this->login = DoctorOutFixtures::login($this->doctor);
    DoctorOutFixtures::works($this->doctor);
    $this->slot = BookingFixtures::slot($this->doctor, DoctorOutFixtures::AT);
    $this->booking = MyBookingFixtures::paid($this->user, $this->person->id, $this->slot);
    $this->row = fn (string $id): object => DB::table('booking_interventions')->where('id', $id)->sole();
});

/** Refused: the word of the refusal, and nothing at all has changed. */
function wp19b_refused(Closure $act): string
{
    $all = fn (): array => [...MyBookingFixtures::picture(), DB::table('booking_interventions')->count(), DB::table('support_tasks')->count(), DB::table('schedule_exceptions')->count()];
    $before = $all();
    $word = null;
    try {
        $act();
    } catch (BookingProblem $no) {
        $word = $no->problem;
    } catch (StaleWrite) {
        $word = 'stale_write';
    } catch (NotFoundHttpException) {
        $word = '404';
    }
    expect($all())->toEqual($before);

    return $word ?? throw new LogicException('it went through');
}

/** @return list<string> the starts a guest is offered with this doctor */
function wp19b_onSale(string $doctorId): array
{
    return CalendarFixtures::starts($doctorId);
}

it('cancels: everything back, a leave for exactly this time, a task for the office, and the words of the reason in one place', function (): void {
    $done = DoctorOutFixtures::cancel($this->login, $this->booking);
    $booking = $this->booking->refresh();

    expect([$booking->status, $booking->refund_bp, $booking->refund_reason])->toBe(['cancelled', 10000, 'doctor_unavailable'])
        // The time is not sold again: it went out of the plan before it was let go.
        ->and(CalendarFixtures::state($this->slot)[0])->toBe('void')->and(wp19b_onSale($this->doctor))->not->toContain(DoctorOutFixtures::AT)->toContain('2027-01-18 09:30')
        ->and((array) DB::table('schedule_exceptions')->where('doctor_id', $this->doctor)->sole(['kind', 'starts_at', 'ends_at', 'note']))
        ->toBe(['kind' => 'leave', 'starts_at' => '2027-01-18 03:00:00+00', 'ends_at' => '2027-01-18 03:30:00+00', 'note' => null])
        ->and([$done->action, $done->decision, $done->actedBy, $done->newStart])->toBe(['cancel', 'not_needed', $this->login->id, null]);

    $row = ($this->row)($done->id);
    $task = DB::table('support_tasks')->where('id', $row->support_task_id)->sole();
    expect($row->reason)->toBe(DoctorOutFixtures::REASON)
        ->and([$task->kind, $task->status, $task->booking_id, $task->person_id])->toBe(['care_call', 'open', $booking->id, $this->person->id]);

    $elsewhere = '';
    foreach (['audit_logs', 'notifications', 'message_logs', 'bookings', 'booking_status_history', 'support_tasks', 'schedule_exceptions'] as $table) {
        $elsewhere .= DB::table($table)->selectRaw("string_agg({$table}::text, ' ') AS words")->value('words');
    }
    expect($elsewhere)->not->toContain('high fever')->not->toContain(hash('sha256', DoctorOutFixtures::REASON))
        ->and(AccessFixtures::audits('booking.doctor_acted'))->toHaveCount(1);
    expect(AccessFixtures::notices($this->user, BookingNotices::OUT_CANCELLED))->toBe(1)
        ->and(AccessFixtures::notices($this->user, BookingNotices::CANCELLED))->toBe(0)
        ->and(AccessFixtures::notices($this->login, BookingNotices::FOR_DOCTOR_CANCELLED))->toBe(1);
});

it('needs no second leave where one lies already', function (): void {
    CalendarFixtures::exception($this->doctor, 'leave', '2027-01-18 08:00', '2027-01-18 12:00');
    DoctorOutFixtures::cancel($this->login, $this->booking);

    expect(DB::table('schedule_exceptions')->where('doctor_id', $this->doctor)->count())->toBe(1)->and($this->booking->refresh()->status)->toBe('cancelled');
});

it('takes the patient to another own time: booked there, the old time gone, and the move is the doctor\'s', function (): void {
    $new = DoctorOutFixtures::time($this->doctor, '2027-01-19 10:00');
    $done = DoctorOutFixtures::reschedule($this->login, $this->booking, $new);
    $booking = $this->booking->refresh();

    expect([$booking->status, $booking->slot_id, $booking->doctor_id, $booking->fee_taka, $booking->scheduled_start?->toIso8601ZuluString()])
        ->toBe(['confirmed', $new, $this->doctor, 500, '2027-01-19T04:00:00Z'])
        ->and(CalendarFixtures::state($this->slot)[0])->toBe('void')->and(CalendarFixtures::state($new)[0])->toBe('booked')
        ->and((array) DB::table('booking_moves')->where('booking_id', $booking->id)->sole(['cause', 'moved_by', 'agreed_at']))
        ->toBe(['cause' => 'doctor_moved', 'moved_by' => $this->login->id, 'agreed_at' => null])
        ->and([$done->decision, $done->newStart?->toIso8601ZuluString()])->toBe(['not_needed', '2027-01-19T04:00:00Z'])
        ->and(AccessFixtures::notices($this->user, BookingNotices::OUT_MOVED))->toBe(1)
        ->and(AccessFixtures::notices($this->login, BookingNotices::FOR_DOCTOR_MOVED_BY_US))->toBe(1)
        ->and($this->money->calls)->toBe([]);
});

it('gives the patient at once to a doctor who costs the same or less, and calls the money for both', function (int $taka): void {
    $other = DoctorOutFixtures::colleague($this->doctor, $taka);
    $done = DoctorOutFixtures::pass($this->login, $this->booking, $other, $taka);
    $booking = $this->booking->refresh();
    $row = ($this->row)($done->id);

    expect([$booking->status, $booking->doctor_id, $booking->slot_id, $booking->fee_taka])->toBe(['confirmed', $other, DoctorOutFixtures::slotOf($other), $taka])
        ->and($booking->scheduled_start?->toIso8601ZuluString())->toBe('2027-01-18T03:00:00Z')
        ->and($booking->fee_schedule_id)->toBe(DB::table('fee_schedules')->where('doctor_id', $other)->value('id'))
        ->and(CalendarFixtures::state($this->slot)[0])->toBe('void')->and(CalendarFixtures::state($booking->slot_id)[0])->toBe('booked')
        ->and([$done->decision, (int) $row->old_fee_taka, (int) $row->new_fee_taka, (int) $row->fee_difference_taka, $row->decision_due_at])->toBe(['not_needed', 500, $taka, $taka - 500, null])
        ->and($this->money->calls)->toBe(["credit {$done->id}"])
        ->and(DB::table('booking_moves')->where('booking_id', $booking->id)->value('cause'))->toBe('doctor_passed')
        ->and(AccessFixtures::notices($this->user, BookingNotices::OUT_PASSED))->toBe(1)
        ->and(AccessFixtures::notices($this->login, BookingNotices::FOR_DOCTOR_GIVEN_AWAY))->toBe(1)
        ->and(AccessFixtures::notices(DoctorOutFixtures::login($other), BookingNotices::FOR_DOCTOR_NEW))->toBe(1);
    // One second later the first doctor may do nothing with it, not even learn that it exists.
    expect(wp19b_refused(fn () => DoctorOutFixtures::cancel($this->login, $booking)))->toBe('404');
})->with(['the same' => [500], 'less' => [300]]);

it('counts only a yes that is later than the pass: one of the same moment was for the doctor before', function (): void {
    $yes = fn (): string => app(GiveBookingConsent::class)->handle($this->user, $this->person->id, $this->booking->id, 1, 'en');
    $holds = function (): array {
        app()->forgetScopedInstances();
        $record = DB::table('consults')->where('booking_id', $this->booking->id)->value('consent_record_id');

        // The way of the form and the papers, and the way of the call.
        return [app(ConsentHolds::class)->for($this->booking->refresh()), app(ConsentHolds::class)->holds($this->booking->id, $record)];
    };
    $yes();
    expect($holds())->toBe([true, true]);
    DoctorOutFixtures::pass($this->login, $this->booking, DoctorOutFixtures::colleague($this->doctor, 500), 500);
    expect($holds())->toBe([false, false]);

    $this->clock->advance('1 second');
    $yes();
    expect($holds())->toBe([true, true]);
});

it('says once that the booking has moved when another doctor has it, and nothing while the patient is only asked', function (int $taka, int $times): void {
    // What was prepared for the first doctor is thrown away on this event (WP-20), so a pass without it would show it to the second one.
    Event::fake([BookingMoved::class]);
    DoctorOutFixtures::pass($this->login, $this->booking, DoctorOutFixtures::colleague($this->doctor, $taka), $taka);

    Event::assertDispatchedTimes(BookingMoved::class, $times);
    if ($times === 1) {
        Event::assertDispatched(BookingMoved::class, fn (BookingMoved $event): bool => $event->bookingId === $this->booking->id);
    }
})->with(['passed at once' => [500, 1], 'only offered' => [800, 0]]);

it('moves nothing for a dearer doctor: the time is held, and the patient is asked', function (): void {
    $other = DoctorOutFixtures::colleague($this->doctor, 800);
    $done = DoctorOutFixtures::pass($this->login, $this->booking, $other, 800);
    $booking = $this->booking->refresh();
    $held = DB::table('slots')->where('id', DoctorOutFixtures::slotOf($other))->sole();

    expect([$booking->status, $booking->doctor_id, $booking->slot_id, $booking->fee_taka])->toBe(['confirmed', $this->doctor, $this->slot, 500])
        ->and([$done->decision, $done->differenceTaka, $done->decisionDueAt?->toIso8601ZuluString()])->toBe(['pending', 300, '2027-01-15T06:30:00Z'])
        ->and([$held->status, $held->hold_expires_at])->toBe(['held', '2027-01-15 06:30:00+00'])
        ->and($this->money->calls)->toBe([])->and(DB::table('booking_moves')->count())->toBe(0)
        ->and(AccessFixtures::notices($this->user, BookingNotices::OUT_OFFER))->toBe(1)
        ->and(AccessFixtures::notices(DoctorOutFixtures::login($other), BookingNotices::FOR_DOCTOR_NEW))->toBe(0);

    // The leave has marked the booking for the clash job; while the question is open it says nothing else.
    app()->call([new TellPatientsDoctorIsOutJob([$this->slot]), 'handle']);
    expect($booking->refresh()->doctor_out_since)->toBeNull()->and(AccessFixtures::notices($this->user, BookingNotices::DOCTOR_CANNOT_COME))->toBe(0);

    // One question at a time; a cancel ends it.
    $third = DoctorOutFixtures::colleague($this->doctor, 400);
    expect(wp19b_refused(fn () => DoctorOutFixtures::pass($this->login, $booking, $third, 400)))->toBe('offer_open');
    DoctorOutFixtures::cancel($this->login, $booking);
    expect($booking->refresh()->status)->toBe('cancelled')->and(CalendarFixtures::state($held->id)[0])->toBe('open')
        ->and(($this->row)($done->id)->patient_decision)->toBe('lapsed')->and($this->money->calls)->toBe(["lapse {$done->id}"]);
});

it('never lets an offer outlive the start', function (): void {
    $this->clock->advance('2 days 20 hours 50 minutes');
    $done = DoctorOutFixtures::pass($this->login, $this->booking, DoctorOutFixtures::colleague($this->doctor, 800), 800);

    expect($done->decisionDueAt?->toIso8601ZuluString())->toBe('2027-01-18T03:00:00Z');
});

it('answers the second tap with one key as the first, and does nothing again', function (): void {
    $key = (string) Str::uuid7();
    $version = MyBookingFixtures::version($this->booking->id);
    $first = DoctorOutFixtures::cancel($this->login, $this->booking, $key, $version);
    $again = DoctorOutFixtures::cancel($this->login, $this->booking, $key, $version);

    expect($again)->toEqual($first)->and(DB::table('booking_interventions')->count())->toBe(1)->and(DB::table('support_tasks')->count())->toBe(1);
    $new = DoctorOutFixtures::time($this->doctor, '2027-01-19 10:00');
    expect(wp19b_refused(fn () => DoctorOutFixtures::reschedule($this->login, $this->booking, $new, $key)))->toBe('tap_used');
});

it('refuses what is too late, old or not free, and changes nothing', function (string $word, Closure $prepare, Closure $act): void {
    $other = DoctorOutFixtures::colleague($this->doctor, 500);
    $prepare($other);
    expect(wp19b_refused(fn () => $act($other)))->toBe($word);
})->with([
    'the start is reached' => ['too_late_for_doctor', fn () => test()->clock->advance('2 days 21 hours'), fn () => DoctorOutFixtures::cancel(test()->login, test()->booking)],
    'the consult has begun' => ['too_late_for_doctor', function (): void {
        $consult = DB::table('consults')->where('booking_id', test()->booking->id);
        $yes = ConsentRecord::factory()->create(['person_id' => test()->person->id, 'context' => 'consult', 'consult_id' => $consult->value('id')]);
        $consult->update(['consent_record_id' => $yes->id, 'status' => 'in_progress', 'started_at' => '2027-01-15 06:00+00']);
    }, fn () => DoctorOutFixtures::cancel(test()->login, test()->booking)],
    'not paid' => ['not_open_any_more', fn () => DB::table('bookings')->where('id', test()->booking->id)->update(['status' => 'pending_payment', 'pay_by' => '2027-01-15 06:09+00']), fn () => DoctorOutFixtures::cancel(test()->login, test()->booking)],
    'an old page' => ['stale_write', fn () => null, fn () => DoctorOutFixtures::cancel(test()->login, test()->booking, version: '"0-old"')],
    'another price than the page showed' => ['price_changed', fn () => null, fn (string $other) => DoctorOutFixtures::pass(test()->login, test()->booking, $other, 450)],
    'the time is sold' => ['slot_taken', fn (string $other) => CalendarFixtures::hold(DoctorOutFixtures::slotOf($other)), fn (string $other) => DoctorOutFixtures::pass(test()->login, test()->booking, $other, 500)],
    'a time that does not exist' => ['slot_taken', fn () => null, fn () => DoctorOutFixtures::reschedule(test()->login, test()->booking, (string) Str::uuid7())],
    'another time of the other doctor' => ['slot_taken', fn (string $other) => BookingFixtures::slot($other, '2027-01-18 11:00'), fn (string $other) => DoctorOutFixtures::pass(test()->login, test()->booking, $other, 500, at: '2027-01-18 11:00')],
    'a new time of somebody else' => ['slot_taken', fn () => null, fn (string $other) => DoctorOutFixtures::reschedule(test()->login, test()->booking, DoctorOutFixtures::slotOf($other))],
    'a doctor of another field' => ['slot_taken', fn () => BookingFixtures::slot(test()->stranger = CalendarFixtures::doctor(), DoctorOutFixtures::AT), fn () => DoctorOutFixtures::pass(test()->login, test()->booking, test()->stranger, 500)],
    'the patient has another consult then' => ['patient_busy', function (): void {
        $elsewhere = CalendarFixtures::doctor();
        MyBookingFixtures::paid(test()->user, test()->person->id, BookingFixtures::slot($elsewhere, '2027-01-19 10:15'));
        test()->new = DoctorOutFixtures::time(test()->doctor, '2027-01-19 10:00');
    }, fn () => DoctorOutFixtures::reschedule(test()->login, test()->booking, test()->new)],
]);

it('lets the office and the supervisor of a running shift act, and everybody else sees nothing', function (string $who, bool $may): void {
    $as = [
        'the office' => fn (): User => $this->office,
        'the supervisor now' => function (): User {
            $shift = CalendarFixtures::shift([], '2027-01-15 11:00', '2027-01-15 15:00');

            return DoctorOutFixtures::login((string) DB::table('duty_shift_members')->where('duty_shift_id', $shift)->where('role', 'supervisor')->value('doctor_id'), 'SUP');
        },
        'a supervisor whose shift is over' => function (): User {
            $shift = CalendarFixtures::shift([], '2027-01-15 06:00', '2027-01-15 11:30');

            return DoctorOutFixtures::login((string) DB::table('duty_shift_members')->where('duty_shift_id', $shift)->where('role', 'supervisor')->value('doctor_id'), 'SUP');
        },
        'another doctor' => fn (): User => DoctorOutFixtures::login(CalendarFixtures::doctor()),
        'finance' => fn (): User => AccessFixtures::staff(['FIN']),
        'the patient' => fn (): User => $this->user,
        'the suspended doctor' => function (): User {
            DB::table('doctors')->where('id', $this->doctor)->update(['status' => 'suspended', 'is_bookable' => false]);

            return $this->login;
        },
    ][$who]();

    if ($may) {
        expect(DoctorOutFixtures::cancel($as, $this->booking)->actedBy)->toBe($as->id)->and($this->booking->refresh()->status)->toBe('cancelled');
    } else {
        expect(wp19b_refused(fn () => DoctorOutFixtures::cancel($as, $this->booking)))->toBe('404');
    }
})->with([
    ['the office', true], ['the supervisor now', true], ['a supervisor whose shift is over', false], ['another doctor', false], ['finance', false],
    ['the patient', false], ['the suspended doctor', false],
]);

it('is never for the own side: whoever is the patient cannot act for the doctor', function (): void {
    $patient = AccessFixtures::staff();
    DB::table('bookings')->where('id', $this->booking->id)->update(['booked_by_user_id' => $patient->id]);

    expect(wp19b_refused(fn () => DoctorOutFixtures::cancel($patient, $this->booking)))->toBe('404');
});

it('tells the office once in a month about a doctor who often cannot come, and blocks nobody', function (): void {
    foreach (range(1, 5) as $day) {
        $booking = MyBookingFixtures::paid($this->user, $this->person->id, DoctorOutFixtures::time($this->doctor, "2027-01-2{$day} 09:00"));
        DoctorOutFixtures::cancel($this->login, $booking);
        expect(AccessFixtures::notices($this->office, BookingNotices::FOR_OFFICE_OFTEN_OUT))->toBe($day > 3 ? 1 : 0, "after {$day}");
    }
});
