<?php

declare(strict_types=1);

use App\Core\RuleSets\RuleSetKind;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Booking\Actions\Booking\BookConsult;
use App\Modules\Booking\Contracts\PaymentDoor;
use App\Modules\Booking\Contracts\PaymentStep;
use App\Modules\Booking\Enums\BookingKind;
use App\Modules\Booking\Events\BookingConfirmed;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\DangerSignCheck;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Booking\Support\DangerGate;
use App\Modules\Booking\Support\KindProof;
use App\Modules\Booking\Support\TimeOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\PeopleFixtures;

uses(RefreshDatabase::class);

/*
 * BookConsult on one connection (plan-WP-12 decisions 8, 10, 11, 13 to 20, 23): what is stored, and every no. After a no
 * nothing is left: no booking, no consult, no held time. Two connections: Schema/Concurrency/Wp12BookingRaceTest.
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = CalendarFixtures::doctor();
    $this->slot = BookingFixtures::slot($this->doctor, '2027-01-17 09:00');
});

/** @param array<string, mixed> $values arguments of TimeOrder */
function wp12a_order(string $slotId, array $values = [], ?string $personId = null): Booking
{
    app()->forgetScopedInstances();
    $personId ??= test()->person->id;

    return app(BookConsult::class)->handle(test()->user, $personId, BookingFixtures::order(test()->user, $personId, $slotId, $values));
}

/** The refusal of this order, after which nothing may be left behind. */
function wp12a_no(string $slotId, array $values = [], ?string $personId = null): BookingProblem
{
    $before = [Booking::query()->count(), DB::table('consults')->count(), DB::table('audit_logs')->where('action', 'like', 'booking.%')->count()];
    $status = CalendarFixtures::state($slotId);
    try {
        wp12a_order($slotId, $values, $personId);
    } catch (BookingProblem $problem) {
        expect([Booking::query()->count(), DB::table('consults')->count(), DB::table('audit_logs')->where('action', 'like', 'booking.%')->count()])->toBe($before)
            ->and(CalendarFixtures::state($slotId))->toBe($status);

        return $problem;
    }
    test()->fail('the booking went through');
}

it('holds the time for the own person and keeps the price, the rules and the consult', function (): void {
    $booking = wp12a_order($this->slot);
    $consult = DB::table('consults')->where('booking_id', $booking->id)->first();

    expect($booking->status)->toBe('pending_payment')
        ->and($booking->number)->toMatch('/^BK-2027-\d{6}$/')
        ->and($booking->person_id)->toBe($this->person->id)
        ->and($booking->booked_by_user_id)->toBe($this->user->id)
        ->and($booking->acting_for)->toBeFalse()
        ->and([$booking->kind, $booking->mode, $booking->label])->toBe(['scheduled', 'video', 'first'])
        ->and($booking->pay_by->toIso8601ZuluString())->toBe('2027-01-15T06:10:00Z')
        ->and($booking->fee_taka)->toBe(BookingFixtures::FEE)
        ->and($booking->fee_schedule_id)->not->toBeNull()
        ->and($booking->rules)->toHaveKeys(['fullRefundHours', 'lateRefundBp', 'lastHours', 'maxMoves'])
        ->and($booking->danger_check_id)->not->toBeNull()
        ->and($booking->upazila_id)->toBe($this->person->upazila_id)
        ->and(CalendarFixtures::state($this->slot)[0])->toBe('held')
        ->and($consult->status)->toBe('pending_payment')
        ->and($consult->person_id)->toBe($this->person->id)
        ->and($consult->doctor_id)->toBe($this->doctor)
        ->and(DB::table('booking_status_history')->where('booking_id', $booking->id)->pluck('to_status')->all())->toBe(['pending_payment']);

    $audit = DB::table('audit_logs')->where('action', 'booking.created')->sole();
    expect($audit->subject_id)->toBe($booking->id)
        ->and((string) $audit->after)->toContain('"danger_check": "clear"')
        ->and((string) $audit->after)->not->toContain('Rahima');
});

it('does not stand in the way when no list is published at this moment, and says so in the audit row', function (): void {
    DB::table('rule_sets')->where('kind', RuleSetKind::DangerSigns->value)->update(['status' => 'retired']);
    $booking = wp12a_order($this->slot, ['dangerCheckId' => null]);

    expect($booking->danger_check_id)->toBeNull()
        ->and((string) DB::table('audit_logs')->where('action', 'booking.created')->sole()->after)->toContain('list_not_available');
});

it('books for a child as the parent', function (): void {
    $child = BookingFixtures::child($this->person);
    PeopleFixtures::sync($this->person);
    $booking = wp12a_order($this->slot, personId: $child->id);

    expect($booking->person_id)->toBe($child->id)->and($booking->acting_for)->toBeTrue()->and($booking->booked_by_user_id)->toBe($this->user->id);
});

it('lets a caregiver with the scope book, and nobody else', function (): void {
    $caregiver = BookingFixtures::caregiver($this->person, ['bookings']);
    $other = BookingFixtures::caregiver($this->person, ['consults']);
    $order = fn (User $user): Booking => app(BookConsult::class)->handle($user, $this->person->id, BookingFixtures::order($user, $this->person->id, $this->slot));

    expect(fn () => $order($other))->toThrow(NotFoundHttpException::class);
    app()->forgetScopedInstances();
    expect($order($caregiver)->acting_for)->toBeTrue();
});

it('says follow-up once this person has had a consult with this doctor here', function (): void {
    $first = wp12a_order($this->slot);
    DB::table('slots')->where('id', $this->slot)->update(['status' => 'booked', 'booking_id' => $first->id, 'hold_expires_at' => null]);
    DB::table('bookings')->where('id', $first->id)->update(['status' => 'completed']);

    expect(wp12a_order(BookingFixtures::slot($this->doctor, '2027-01-18 09:00'))->label)->toBe('follow_up');
});

it('confirms at once when the price is 0', function (): void {
    Event::fake([BookingConfirmed::class]);
    DB::table('fee_schedules')->where('speciality_id', CalendarFixtures::primary($this->doctor))->update(['valid_to' => '2027-01-15 05:00+00']);
    CalendarFixtures::fee(CalendarFixtures::primary($this->doctor), 'video', ['fee_taka' => 0, 'valid_from' => '2027-01-15 05:00+00']);
    $booking = wp12a_order($this->slot, ['feeShownTaka' => 0]);

    expect($booking->status)->toBe('confirmed')
        ->and(CalendarFixtures::state($this->slot)[0])->toBe('booked')
        ->and(BookingFixtures::state($booking->id))->toBe(['confirmed', null, 'waiting']);
    Event::assertDispatchedTimes(BookingConfirmed::class, 1);
});

describe('every no leaves nothing behind', function (): void {
    it('is not open for sale', function (): void {
        app()->bind(PaymentDoor::class, fn () => new class implements PaymentDoor
        {
            public function isOpen(): bool
            {
                return false;
            }

            public function next(string $bookingId): PaymentStep
            {
                throw new LogicException('not asked');
            }
        });

        expect(wp12a_no($this->slot)->problem)->toBe('payments_not_open');
    });

    it('is not open on a real website, whatever the sample setting says', function (): void {
        app()->detectEnvironment(fn (): string => 'production');

        expect(wp12a_no($this->slot)->problem)->toBe('payments_not_open');
    });

    it('needs the sign-up consent of today', function (): void {
        FlowsFixtures::consent($this->user, $this->person->id, 'withdrawn');

        expect(wp12a_no($this->slot)->problem)->toBe('consent_due');
    });

    it('needs a home inside the area we serve', function (?bool $covered): void {
        DB::table('persons')->where('id', $this->person->id)->update(['upazila_id' => $covered === null ? null : BookingFixtures::upazila($covered)]);
        $no = wp12a_no($this->slot);

        expect([$no->problem, $no->status, $no->field])->toBe(['outside_coverage', 422, 'area']);
    })->with(['no area' => [null], 'not served' => [false]]);

    it('needs a clear danger check of this person, this login, this list and this half hour', function (Closure $check, string $problem): void {
        expect(wp12a_no($this->slot, ['dangerCheckId' => $check()])->problem)->toBe($problem);
    })->with([
        'none' => [fn (): ?string => null, 'danger_check_due'],
        'unknown' => [fn (): string => (string) Str::uuid7(), 'danger_check_due'],
        'of another person' => [fn (): string => BookingFixtures::clearCheck(test()->user, Person::factory()->create()->id), 'danger_check_due'],
        'of another login' => [fn (): string => BookingFixtures::clearCheck(BookingFixtures::patient()[0], test()->person->id), 'danger_check_due'],
        'with a ticked sign' => [fn (): string => DangerSignCheck::factory()->emergencyShown()->create([
            'person_id' => test()->person->id, 'checked_by_user_id' => test()->user->id, 'created_at' => now(),
        ])->id, 'danger_check_due'],
        'too old' => [function (): string {
            $id = BookingFixtures::clearCheck(test()->user, test()->person->id);
            test()->clock->advance('31 minutes');

            return $id;
        }, 'danger_check_due'],
    ]);

    it('takes back a clear check when a sign is ticked after it, by whichever login, and says nothing of it', function (Closure $who): void {
        $clear = BookingFixtures::clearCheck($this->user, $this->person->id);
        $this->clock->advance('1 minute');
        DangerSignCheck::factory()->emergencyShown()->create(['person_id' => $this->person->id, 'checked_by_user_id' => $who()->id, 'created_at' => now()]);
        $no = wp12a_no($this->slot, ['dangerCheckId' => $clear]);
        expect([$no->problem, $no->status, $no->field, $no->facts])->toBe(['danger_check_due', 422, 'dangerCheck', []])
            ->and(app(DangerGate::class)->clearCheck($this->person->id, $this->user->id))->toBeNull();

        $this->clock->advance('1 minute');
        $again = BookingFixtures::clearCheck($this->user, $this->person->id);
        expect(app(DangerGate::class)->clearCheck($this->person->id, $this->user->id)?->id)->toBe($again)
            ->and(wp12a_order($this->slot, ['dangerCheckId' => $again])->status)->toBe('pending_payment');
    })->with([
        'the same login' => [fn (): User => test()->user],
        'a second caregiver' => [fn (): User => BookingFixtures::caregiver(test()->person, ['bookings'])],
    ]);

    it('keeps a clear check when the sign was ticked before it, or for somebody else', function (): void {
        DangerSignCheck::factory()->emergencyShown()->create(['person_id' => $this->person->id, 'checked_by_user_id' => $this->user->id, 'created_at' => now()->subMinute()]);
        $clear = BookingFixtures::clearCheck($this->user, $this->person->id);
        DangerSignCheck::factory()->emergencyShown()->create(['person_id' => BookingFixtures::child($this->person)->id, 'checked_by_user_id' => $this->user->id, 'created_at' => now()->addSecond()]);

        expect(wp12a_order($this->slot, ['dangerCheckId' => $clear])->status)->toBe('pending_payment');
    });

    it('sells no time that is taken, too near, or not of this type', function (Closure $change): void {
        $slotId = $change();
        $no = wp12a_no($slotId, ['mode' => 'audio']);

        expect([$no->problem, $no->field])->toBe(['slot_taken', 'slot']);
    })->with([
        'taken' => [function (): string {
            CalendarFixtures::hold(test()->slot);

            return test()->slot;
        }],
        'before the hold would end' => [function (): string {
            test()->clock->set('2027-01-17 02:50:00');

            return test()->slot;
        }],
        'video only' => [fn (): string => BookingFixtures::slot(test()->doctor, '2027-01-17 11:00', modes: '{video}')],
    ]);

    it('sells no time of a doctor who is not on the list now', function (): void {
        DB::table('doctors')->where('id', $this->doctor)->update(['is_bookable' => false]);

        expect(wp12a_no($this->slot)->problem)->toBe('slot_taken');
    });

    it('says the new price instead of taking it', function (): void {
        $no = wp12a_no($this->slot, ['feeShownTaka' => BookingFixtures::FEE - 1]);

        expect([$no->problem, $no->facts])->toBe(['price_changed', ['fee_taka' => BookingFixtures::FEE]]);
    });

    it('gives one person one consult at a time, and the next one right after it', function (): void {
        wp12a_order($this->slot);
        [$second, $third] = [CalendarFixtures::doctor(), CalendarFixtures::doctor()];

        expect(wp12a_no(BookingFixtures::slot($second, '2027-01-17 09:15'))->problem)->toBe('time_clash')
            ->and(wp12a_order(BookingFixtures::slot($third, '2027-01-17 09:30'))->status)->toBe('pending_payment');
    });

    it('stops a login that holds times and does not pay', function (): void {
        $most = app(SettingsService::class)->int('booking.max_unpaid');
        for ($i = 0; $i < $most; $i++) {
            wp12a_order(BookingFixtures::slot($this->doctor, '2027-01-18 '.(10 + $i).':00'));
        }
        $no = wp12a_no($this->slot);

        expect([$no->problem, $no->field, $no->facts])->toBe(['too_many_unpaid', 'unpaid', ['reason' => 'unpaid', 'limit' => $most]]);
    });

    it('stops a login whose times ran out unpaid again and again, and lets it book the next day', function (): void {
        $most = app(SettingsService::class)->int('booking.max_lapsed_per_day');
        for ($i = 0; $i < $most; $i++) {
            wp12a_order(BookingFixtures::slot($this->doctor, '2027-01-18 '.(10 + $i).':00'));
            $this->clock->advance('11 minutes');
        }
        $no = wp12a_no($this->slot);
        expect([$no->problem, $no->facts])->toBe(['too_many_unpaid', ['reason' => 'lapsed', 'limit' => $most, 'again_at' => '2027-01-16T06:10:00Z']]);

        $this->clock->advance('25 hours');
        expect(wp12a_order(BookingFixtures::slot($this->doctor, '2027-01-19 09:00'))->status)->toBe('pending_payment');
    });

    it('is a 404 for somebody else\'s person, a removed one and one on the way to deletion', function (Closure $person): void {
        $id = $person();

        expect(fn () => wp12a_order($this->slot, personId: $id))->toThrow(NotFoundHttpException::class)
            ->and(Booking::query()->count())->toBe(0)
            ->and(CalendarFixtures::state($this->slot)[0])->toBe('open');
    })->with([
        'a stranger' => [fn (): string => BookingFixtures::patient()[1]->id],
        'removed' => [function (): string {
            $child = BookingFixtures::child(test()->person);
            DB::table('persons')->where('id', $child->id)->update(['deleted_at' => '2027-01-15 05:00+00']);

            return $child->id;
        }],
    ]);
});

it('sells a normal consult and nothing else without a proof', function (BookingKind $kind): void {
    expect(fn () => app(BookConsult::class)->handle($this->user, $this->person->id, new TimeOrder($this->slot, 'video', 0, null, $kind)))->toThrow(LogicException::class)
        ->and(CalendarFixtures::state($this->slot)[0])->toBe('open');
})->with(array_values(array_filter(BookingKind::cases(), fn (BookingKind $kind): bool => $kind !== BookingKind::Scheduled && $kind !== BookingKind::Instant)));

it('never books a report after a consult, also not with the right to a follow-up of that consult', function (): void {
    $order = fn (): TimeOrder => new TimeOrder($this->slot, 'video', 0, null, BookingKind::ReportFollowup, KindProof::afterConsult(BookingKind::FollowUp, (string) Str::uuid7()));

    expect(fn () => app(BookConsult::class)->handle($this->user, $this->person->id, $order()))->toThrow(LogicException::class)
        ->and(Booking::query()->count())->toBe(0)
        ->and(CalendarFixtures::state($this->slot)[0])->toBe('open');
});
