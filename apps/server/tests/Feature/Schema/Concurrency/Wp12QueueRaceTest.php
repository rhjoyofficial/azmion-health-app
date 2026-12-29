<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\PermissionLookup;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Booking\Actions\Booking\CancelBooking;
use App\Modules\Booking\Actions\Booking\ConfirmBooking;
use App\Modules\Booking\Actions\Queue\AcceptOffer;
use App\Modules\Booking\Actions\Queue\JoinQueue;
use App\Modules\Booking\Actions\Queue\RunQueue;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\BookingPermissions;
use App\Modules\Booking\Support\CancelBy;
use App\Modules\Booking\Support\InstantOrder;
use App\Modules\Booking\Support\PaidBy;
use App\Modules\Booking\Support\PatientLine;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Support\DutySeats;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BookingFixtures;
use Tests\Support\QueueFixtures as Q;
use Tests\Support\RacePair;
use Tests\Support\RosterFixtures;

/*
 * The races of "a doctor now" (plan-WP-12, "Races" R7 to R11, R15, R16): two connections that commit, at READ COMMITTED and at
 * REPEATABLE READ, ordered by the database and never by a pause (RacePair).
 */

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    Queue::fake();
    $this->pair = new RacePair;
    // The roles are not what is raced, and this database holds none.
    app()->bind(PermissionLookup::class, fn (): PermissionLookup => new class implements PermissionLookup
    {
        public function permissionsFor(User $user): array
        {
            return [BookingPermissions::OFFER_ANSWER];
        }
    });
    [$this->one, $this->two, $this->shift] = $this->pair->committed(function (): array {
        BookingFixtures::shop();
        $doctors = [RosterFixtures::doctor(name: 'One'), RosterFixtures::doctor(name: 'Two')];

        return [...$doctors, Q::shift(...$doctors)];
    });
});

afterEach(function (): void {
    $this->pair->down();
});

/** Only this doctor is switched on. */
function w12b_only(object $test, Doctor $doctor): void
{
    $test->pair->committed(function () use ($test, $doctor): void {
        Q::seats($test->shift, 'off');
        Q::seats($test->shift, 'available', $doctor);
    });
}

/** A patient in the line who holds the offer of doctor One. */
function w12b_offered(object $test): Booking
{
    w12b_only($test, $test->one);
    $booking = $test->pair->committed(fn (): Booking => Q::inLine());
    $test->pair->committed(fn () => Q::tick());

    return $booking;
}

/** @return list<string|null> booking, entry, seat of doctor One */
function w12b_now(object $test, Booking $booking): array
{
    return $test->pair->on(fn (): array => [Q::state($booking)[0], Q::state($booking)[1], Q::seat($test->shift, $test->one)]);
}

function w12b_accept(object $test, Booking $booking): string
{
    return app(AcceptOffer::class)->handle(Q::login($test->one), Q::entry($booking)->id)->status;
}

function w12b_leaves(Booking $booking, int $shown): string
{
    app()->forgetScopedInstances();

    return app(CancelBooking::class)->handle($booking->id, CancelBy::leave(User::query()->findOrFail($booking->booked_by_user_id), $shown, null))->status;
}

it('R7: two runners give one patient to one doctor, and one doctor one patient', function (string $level, int $patients, int $doctors): void {
    if ($doctors === 1) {
        w12b_only($this, $this->one);
    }
    $this->pair->committed(function () use ($patients): void {
        for ($i = 0; $i < $patients; $i++) {
            Q::inLine();
        }
    });
    $this->pair->race($level, fn () => Q::tick(), fn () => Q::tick());

    $offered = $this->pair->on(fn (): array => DB::table('queue_entries')->where('status', 'offered')->pluck('offered_doctor_id')->all());
    expect($offered)->toHaveCount(1)->and($this->pair->on(fn (): int => DB::table('queue_entries')->count()))->toBe($patients);
})->with(RacePair::LEVELS)->with(['one patient, two doctors' => [1, 2], 'two patients, one doctor' => [2, 1]]);

/*
 * The seat is free again for whoever comes one moment later, so SKIP LOCKED alone does not protect it: the runner has read that the doctor
 * holds nobody, a patient is given to them by hand and committed, and only then the runner takes the seat. The advisory lock stops the
 * runner exactly between the two.
 */
it('R7: a doctor who is given a patient while the runner is on its way to them gets no second one', function (string $level): void {
    w12b_only($this, $this->one);
    [$first, $byHand] = $this->pair->committed(fn (): array => [Q::inLine(), Q::inLine()]);
    $hand = function () use ($byHand): bool {
        DB::select('SELECT pg_advisory_xact_lock(1207)');

        return app(RunQueue::class)->give(Q::entry($byHand)->id, app(DutySeats::class)->lock($this->shift->id, $this->one->id));
    };
    $runner = function (): string {
        $looks = 0;
        DB::listen(function (QueryExecuted $query) use (&$looks): void {
            // The first look counts the free doctors, the second belongs to the first patient.
            if (str_contains($query->sql, 'UNION SELECT assigned_doctor_id') && ++$looks === 2) {
                DB::select('SELECT pg_advisory_xact_lock(1207)');
            }
        });
        Q::tick();

        return "looked {$looks} times";
    };
    $answer = $this->pair->race($level, $hand, $runner);

    expect($answer['waited'])->toBeTrue()->and($answer['error'])->toBeNull()
        ->and($this->pair->on(fn (): array => DB::table('queue_entries')->where('status', 'offered')->pluck('booking_id')->all()))->toBe([$byHand->id])
        ->and($this->pair->on(fn (): ?string => Q::state($first)[1]))->toBe('waiting');
})->with(RacePair::LEVELS);

it('R8: a yes against the end of the seconds is one of the two', function (string $level, bool $yesFirst): void {
    $booking = w12b_offered($this);
    $yes = fn (): string => w12b_accept($this, $booking);
    $over = function (): string {
        $this->clock->advance('31 seconds');
        Q::tick();

        return 'ran';
    };
    $answer = $this->pair->raceThenAgain($level, $yesFirst ? $yes : $over, $yesFirst ? $over : $yes);

    expect(w12b_now($this, $booking))->toBe($yesFirst ? ['assigned', 'assigned', 'busy'] : ['in_queue', 'waiting', 'away'])
        ->and($answer['error'])->toBe($yesFirst ? null : 'offer_expired');
})->with(RacePair::LEVELS)->with(['the yes first' => [true], 'the clock first' => [false]]);

it('R9: a yes against a patient who leaves: one end, and the seat is free', function (string $level, bool $yesFirst): void {
    $booking = w12b_offered($this);
    $yes = fn (): string => w12b_accept($this, $booking);
    $leave = fn (): string => w12b_leaves($booking, 5000);
    $answer = $this->pair->raceThenAgain($level, $yesFirst ? $yes : $leave, $yesFirst ? $leave : $yes);

    expect(w12b_now($this, $booking))->toBe(['cancelled', 'left', 'available'])
        ->and($this->pair->on(fn (): ?string => Q::state($booking)[2]))->toBe($yesFirst ? 'queue_left 5000' : 'queue_left 10000')
        ->and($answer['error'])->toBe($yesFirst ? null : 'offer_expired')->and($answer['waited'])->toBeTrue();
})->with(RacePair::LEVELS)->with(['the yes first' => [true], 'the patient first' => [false]]);

it('R11: a yes against the doctor being switched off: refused, or taken and then back in the line', function (string $level, bool $yesFirst): void {
    $booking = w12b_offered($this);
    $yes = fn (): string => w12b_accept($this, $booking);
    $off = function (): string {
        Q::seats($this->shift, 'off', $this->one);

        return 'off';
    };
    $answer = $this->pair->raceThenAgain($level, $yesFirst ? $yes : $off, $yesFirst ? $off : $yes);
    expect($answer['error'])->toBe($yesFirst ? null : 'offer_expired')->and(w12b_now($this, $booking)[2])->toBe('off');
    $this->pair->committed(fn () => Q::tick());

    expect(w12b_now($this, $booking))->toBe(['in_queue', 'waiting', 'off'])
        ->and($this->pair->on(fn (): ?string => DB::table('bookings')->where('id', $booking->id)->value('doctor_id')))->toBeNull();
})->with(RacePair::LEVELS)->with(['the yes first' => [true], 'off first' => [false]]);

it('R15: leaving against an offer that is made or runs out ends once and keeps nobody', function (string $level, string $runner, bool $leaveFirst): void {
    $booking = $runner === 'makes' ? $this->pair->committed(fn (): Booking => Q::inLine()) : w12b_offered($this);
    $tick = function () use ($runner): string {
        if ($runner === 'takes back') {
            $this->clock->advance('31 seconds');
        }
        Q::tick();

        return 'ran';
    };
    $leave = fn (): string => w12b_leaves($booking, 10000);
    $this->pair->raceThenAgain($level, $leaveFirst ? $leave : $tick, $leaveFirst ? $tick : $leave);

    expect($this->pair->on(fn (): array => Q::state($booking)))->toBe(['cancelled', 'left', 'queue_left 10000', 'cancelled'])
        ->and($this->pair->on(fn (): int => DB::table('queue_entries')->whereNotNull('offered_doctor_id')->count()))->toBe(0)
        ->and($this->pair->on(fn (): int => DB::table('booking_status_history')->where('booking_id', $booking->id)->where('to_status', 'cancelled')->count()))->toBe(1);
})->with(RacePair::LEVELS)->with(['makes', 'takes back'])->with(['the patient first' => [true], 'the runner first' => [false]]);

it('R15: back in the line by hand against leaving: the seat is never left busy', function (string $level, bool $leaveFirst): void {
    $booking = w12b_offered($this);
    $this->pair->committed(fn () => w12b_accept($this, $booking));
    $back = fn (): bool => app(PatientLine::class)->backInLine($booking->id, 'supervisor', 30);
    $leave = fn (): string => w12b_leaves($booking, 5000);
    $answer = $this->pair->raceThenAgain($level, $leaveFirst ? $leave : $back, $leaveFirst ? $back : $leave);

    expect($answer['error'])->toBeNull()
        ->and(w12b_now($this, $booking))->toBe(['cancelled', 'left', $leaveFirst ? 'available' : 'away']);
})->with(RacePair::LEVELS)->with(['the patient first' => [true], 'by hand first' => [false]]);

it('R16: two bookings of one person that are paid at one moment give one place in the line', function (string $level): void {
    // The first ran out, the second waits for its payment; both payments arrive together.
    [$old, $new] = $this->pair->committed(function (): array {
        [$user, $person] = BookingFixtures::patient();
        $old = Q::unpaid($user, $person, ['status' => 'expired', 'pay_by' => now()->subMinute()]);

        return [$old, Q::unpaid($user, $person, ['status' => 'expired', 'pay_by' => now()->subMinute()])];
    });
    $pay = fn (Booking $booking): Closure => fn (): string => app(ConfirmBooking::class)->handle($booking->id, PaidBy::free())->value;
    $answer = $this->pair->raceThenAgain($level, $pay($old), $pay($new));

    expect($answer)->toBe(['waited' => true, 'value' => 'too_late', 'error' => null])
        ->and($this->pair->on(fn (): int => DB::table('queue_entries')->count()))->toBe(1)
        ->and($this->pair->on(fn (): ?string => Q::state($new)[2]))->toBe('hold_expired_paid 10000');
})->with(RacePair::LEVELS);

it('R16: two who tap for one person at one moment get one place, and the later one is shown it', function (string $level): void {
    [$person, $orders] = $this->pair->committed(function (): array {
        [$user, $person] = BookingFixtures::patient();
        Q::price();
        // The link of a caregiver that gives this right is not what is raced: the same login taps on two phones.
        $order = fn (): array => [$user, new InstantOrder('video', Q::FEE, BookingFixtures::clearCheck($user, $person->id))];

        return [$person, [$order(), $order()]];
    });
    $join = fn (array $one): Closure => function () use ($one, $person): string {
        app()->forgetScopedInstances();

        return app(JoinQueue::class)->handle($one[0], $person->id, $one[1])->status;
    };
    $answer = $this->pair->raceThenAgain($level, $join($orders[0]), $join($orders[1]));

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'already_in_line'])
        ->and($this->pair->on(fn (): int => Booking::query()->where('person_id', $person->id)->count()))->toBe(1);
})->with(RacePair::LEVELS);
