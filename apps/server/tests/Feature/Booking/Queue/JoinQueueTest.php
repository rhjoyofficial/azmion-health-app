<?php

declare(strict_types=1);

use App\Core\RuleSets\RuleSetKind;
use App\Models\User;
use App\Modules\Booking\Actions\Booking\CancelBooking;
use App\Modules\Booking\Actions\Queue\JoinQueue;
use App\Modules\Booking\Contracts\PaymentDoor;
use App\Modules\Booking\Contracts\PaymentStep;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\DangerSignCheck;
use App\Modules\Booking\Models\QueueEntry;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Booking\Support\CancelBy;
use App\Modules\Booking\Support\InstantOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\BookingFixtures;
use Tests\Support\QueueFixtures as Q;
use Tests\Support\RosterFixtures;
use Tests\Support\RuleSetFixtures;

uses(RefreshDatabase::class);

/*
 * JoinQueue on one connection (plan-WP-12 decisions 34 to 37 and 40): what is stored, and every no. After a no nothing is left. Two who
 * tap at one moment: Schema/Concurrency/Wp12QueueRaceTest, R16.
 */

beforeEach(function (): void {
    $this->clock = Q::boot();
    Queue::fake();
    BookingFixtures::shop();
    $this->doctor = RosterFixtures::doctor();
    $this->shift = Q::shift($this->doctor);
    Q::price();
    [$this->user, $this->person] = BookingFixtures::signedUp();
});

/** @param array<string, mixed> $values arguments of InstantOrder */
function w12b_join(array $values = [], ?User $booker = null, ?string $personId = null): Booking
{
    app()->forgetScopedInstances();
    $booker ??= test()->user;
    $personId ??= test()->person->id;
    $check = array_key_exists('dangerCheckId', $values) ? $values['dangerCheckId'] : BookingFixtures::clearCheck($booker, $personId);

    return app(JoinQueue::class)->handle($booker, $personId, new InstantOrder(...['mode' => 'video', 'feeShownTaka' => Q::FEE, ...$values, 'dangerCheckId' => $check]));
}

/** The refusal, after which nothing may be left. @param array<string, mixed> $values */
function w12b_joinNo(array $values = [], ?User $booker = null): BookingProblem
{
    $rows = fn (): array => [Booking::query()->count(), DB::table('consults')->count(), QueueEntry::query()->count(), DB::table('audit_logs')->where('action', 'like', 'booking.%')->count()];
    $before = $rows();
    try {
        w12b_join($values, $booker);
    } catch (BookingProblem $problem) {
        expect($rows())->toBe($before);

        return $problem;
    }
    test()->fail('it was sold');
}

function w12b_sign(?User $by = null, int $minutesAgo = 0): string
{
    return DangerSignCheck::factory()->create([
        'person_id' => test()->person->id, 'checked_by_user_id' => ($by ?? test()->user)->id, 'rule_set_id' => RuleSetFixtures::currentActiveSet(RuleSetKind::DangerSigns),
        'outcome' => 'emergency_shown', 'emergency_shown_at' => now(), 'created_at' => now()->subMinutes($minutesAgo),
    ])->id;
}

it('sells an instant consult without a doctor and without a time, and nobody stands in the line before it is paid', function (): void {
    $booking = w12b_join();
    $consult = DB::table('consults')->where('booking_id', $booking->id)->sole();

    expect([$booking->kind, $booking->status, $booking->mode, $booking->doctor_id, $booking->slot_id, $booking->scheduled_start])->toBe(['instant', 'pending_payment', 'video', null, null, null])
        ->and([$booking->fee_taka, $booking->speciality_id, $booking->booked_by_user_id, $booking->acting_for])->toBe([Q::FEE, Q::gp(), $this->user->id, false])
        ->and($booking->fee_schedule_id)->not->toBeNull()
        ->and($booking->pay_by->toIso8601ZuluString())->toBe('2027-01-15T06:10:00Z')
        ->and($booking->rules)->toHaveKeys(['queueLeaveBp', 'queueLeaveAfterDoctorBp'])
        ->and([$consult->person_id, $consult->doctor_id, $consult->status])->toBe([$this->person->id, null, 'pending_payment'])
        ->and(QueueEntry::query()->count())->toBe(0)
        ->and(DB::table('booking_status_history')->where('booking_id', $booking->id)->pluck('to_status')->all())->toBe(['pending_payment'])
        ->and((string) DB::table('audit_logs')->where('action', 'booking.created')->sole()->after)->toContain('"danger_check": "clear"');

    Q::paid($booking);
    expect([Q::entry($booking)->status, Q::entry($booking)->priority])->toBe(['waiting', 0]);
});

it('puts a patient into the line at once when there is nothing to pay', function (): void {
    Q::newPrice(0);
    expect(Q::state(w12b_join(['feeShownTaka' => 0])))->toBe(['in_queue', 'waiting', null, 'waiting']);
});

describe('the danger check', function (): void {
    it('puts a patient first who ticked a sign with this login', function (): void {
        $booking = w12b_join(['dangerCheckId' => w12b_sign(), 'isUrgent' => true]);
        expect(Q::entry(Q::paid($booking))->priority)->toBe(10)
            ->and((string) DB::table('audit_logs')->where('action', 'booking.created')->sole()->after)->toContain('"danger_check": "sign_ticked"');
    });

    it('puts a patient first once for each sign that was ticked', function (): void {
        $sign = w12b_sign();
        // Not paid, so nobody has stood first with it yet.
        DB::table('bookings')->where('id', w12b_join(['dangerCheckId' => $sign, 'isUrgent' => true])->id)->update(['status' => 'expired']);
        $first = Q::paid(w12b_join(['dangerCheckId' => $sign, 'isUrgent' => true]));
        expect(Q::entry($first)->priority)->toBe(10);
        app(CancelBooking::class)->handle($first->id, CancelBy::leave($this->user, 10000, null));

        expect(w12b_joinNo(['dangerCheckId' => $sign, 'isUrgent' => true])->problem)->toBe('danger_check_due');
        // The first booking is paid after all: a place, and not the first one a second time.
        $late = Booking::query()->where('danger_check_id', $sign)->whereKeyNot($first->id)->sole();
        expect(Q::entry(Q::paid($late))->priority)->toBe(0);
        app(CancelBooking::class)->handle($late->id, CancelBy::leave($this->user, 10000, null));
        // Who still has the sign ticks it again and is first again.
        $this->clock->advance('1 minute');
        expect(Q::entry(Q::paid(w12b_join(['dangerCheckId' => w12b_sign(), 'isUrgent' => true])))->priority)->toBe(10);
    });

    it('sells nothing without an answer that counts', function (Closure $order): void {
        $problem = w12b_joinNo($order());
        expect([$problem->problem, $problem->status])->toBe(['danger_check_due', 422]);
    })->with([
        'no check' => [fn (): array => ['dangerCheckId' => null]],
        'an unknown one' => [fn (): array => ['dangerCheckId' => (string) Str::uuid7()]],
        'a sign, and nothing said about it' => [fn (): array => ['dangerCheckId' => w12b_sign()]],
        'a sign that is too old' => [fn (): array => ['dangerCheckId' => w12b_sign(minutesAgo: 31), 'isUrgent' => true]],
        'a sign somebody else ticked' => [fn (): array => ['dangerCheckId' => w12b_sign(BookingFixtures::caregiver(test()->person, ['bookings'])), 'isUrgent' => true]],
        'urgent, with a clear answer' => [fn (): array => ['dangerCheckId' => BookingFixtures::clearCheck(test()->user, test()->person->id), 'isUrgent' => true]],
        'urgent, with no answer' => [fn (): array => ['dangerCheckId' => null, 'isUrgent' => true]],
    ]);

    it('puts nobody first with a sign after which the same login said "none of these"', function (): void {
        $sign = w12b_sign(minutesAgo: 5);
        BookingFixtures::clearCheck($this->user, $this->person->id);
        expect(w12b_joinNo(['dangerCheckId' => $sign, 'isUrgent' => true])->problem)->toBe('danger_check_due');
    });
});

it('is not sold while the line is not open', function (string $code, Closure $make): void {
    $make($this);
    $problem = w12b_joinNo();
    expect([$problem->problem, $problem->status])->toBe([$code, 409]);
})->with([
    'no shift' => ['instant_closed', fn () => DB::table('duty_shifts')->update(['ends_at' => now()])],
    'no general practice' => ['instant_closed', fn () => DB::table('specialities')->update(['is_gp' => false])],
    'every doctor away' => ['instant_no_doctor', fn (object $test) => Q::seats($test->shift, 'away')],
    'a wait that is too long' => ['instant_busy', fn () => [Q::inLine(), Q::inLine(), Q::inLine()]],
]);

it('lets a danger patient into a line that is full for others', function (): void {
    [Q::inLine(), Q::inLine(), Q::inLine()];
    expect(w12b_join(['dangerCheckId' => w12b_sign(), 'isUrgent' => true])->status)->toBe('pending_payment');
});

it('is not sold to a doctor when no other doctor is there', function (): void {
    DB::statement('UPDATE users SET phone_hash = p.phone_hash, phone_enc = p.phone_enc FROM users p WHERE p.id = ? AND users.id = ?', [$this->user->id, $this->doctor->user_id]);
    expect(w12b_joinNo()->problem)->toBe('instant_no_doctor');
});

it('refuses a price that is not the one of the speciality now', function (Closure $make, ?int $now): void {
    $make();
    $problem = w12b_joinNo();
    expect([$problem->problem, $problem->facts])->toBe(['price_changed', ['fee_taka' => $now]]);
})->with([
    'changed' => [fn () => Q::newPrice(350), 350],
    'gone' => [fn () => Q::newPrice(null), null],
    'only for the other way to talk' => [fn () => Q::newPrice(300, 'audio'), null],
]);

it('sells one person one place', function (string $status): void {
    $running = w12b_join();
    DB::table('bookings')->where('id', $running->id)->update(['status' => $status]);
    $caregiver = BookingFixtures::caregiver($this->person, ['bookings']);
    $own = w12b_joinNo();

    expect([$own->problem, $own->status, $own->facts])->toBe(['already_in_line', 409, ['booking_id' => $running->id]])
        ->and(w12b_joinNo([], $caregiver)->facts)->toBe(['booking_id' => $running->id]);
})->with(['pending_payment', 'in_queue']);

it('sells another one after the last has ended', function (): void {
    DB::table('bookings')->where('id', w12b_join()->id)->update(['status' => 'expired']);
    expect(w12b_join()->status)->toBe('pending_payment');
});

it('refuses for the reasons a booked time has too', function (string $code, int $status, Closure $make): void {
    $make($this);
    $problem = w12b_joinNo();
    expect([$problem->problem, $problem->status])->toBe([$code, $status]);
})->with([
    'no payment yet' => ['payments_not_open', 409, fn () => app()->bind(PaymentDoor::class, fn () => new class implements PaymentDoor
    {
        public function isOpen(): bool
        {
            return false;
        }

        public function next(string $bookingId): PaymentStep
        {
            throw new LogicException('not asked');
        }
    })],
    'no area' => ['outside_coverage', 422, fn (object $test) => DB::table('persons')->where('id', $test->person->id)->update(['upazila_id' => null])],
    'too many unpaid' => ['too_many_unpaid', 409, function (object $test): void {
        foreach ([1, 2] as $ignored) {
            Booking::factory()->create(['booked_by_user_id' => $test->user->id, 'status' => 'pending_payment', 'pay_by' => now()->addMinutes(5)]);
        }
    }],
]);

it('knows nobody of whom this login has no right', function (Closure $who): void {
    $before = Booking::query()->count();
    expect(fn () => w12b_join([], $who()))->toThrow(NotFoundHttpException::class)->and(Booking::query()->count())->toBe($before);
})->with([
    'a stranger' => [fn (): User => BookingFixtures::signedUp()[0]],
    'a caregiver without the bookings' => [fn (): User => BookingFixtures::caregiver(test()->person, ['payments'])],
]);
