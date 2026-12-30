<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\PermissionLookup;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Booking\Actions\Queue\AcceptOffer;
use App\Modules\Booking\Actions\Queue\DeclineOffer;
use App\Modules\Booking\Actions\Queue\OfferByHand;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\BookingPermissions;
use App\Modules\Doctors\Actions\Roster\SetDutyStatus;
use App\Modules\Doctors\Enums\DutyAvailability;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Foundation\Support\PermissionKeys;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BookingFixtures;
use Tests\Support\DutyFixtures as Duty;
use Tests\Support\QueueFixtures as Q;
use Tests\Support\RacePair;
use Tests\Support\RosterFixtures;

/*
 * The races of the duty desk (plan-WP-12, "Races" R10, and the no of a doctor against the end of the seconds): two connections that
 * commit, at READ COMMITTED and at REPEATABLE READ, ordered by the database and never by a pause (RacePair).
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
            return [BookingPermissions::OFFER_ANSWER, BookingPermissions::QUEUE_ASSIGN, PermissionKeys::DUTY_STATUS_SET_OWN];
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
function wp12b_g_only(object $test, Doctor $doctor): void
{
    $test->pair->committed(function () use ($test, $doctor): void {
        Q::seats($test->shift, 'off');
        Q::seats($test->shift, 'available', $doctor);
    });
}

function wp12b_g_by_hand(object $test, Booking $booking, Doctor $doctor): string
{
    app()->forgetScopedInstances();
    app(OfferByHand::class)->handle(Duty::leader($test->shift), Q::entry($booking)->id, $doctor->id, Duty::REASON);

    return 'offered';
}

/** @return list<array{0: string, 1: string|null}> each patient of the line, in the order they came */
function wp12b_g_rows(object $test): array
{
    return $test->pair->on(fn (): array => DB::table('queue_entries')->orderBy('entered_at')->orderBy('id')->get(['status', 'offered_doctor_id'])
        ->map(fn (object $row): array => [$row->status, $row->offered_doctor_id])->all());
}

it('R10: by hand against the runner, one patient and two doctors: one offer', function (string $level, bool $handFirst): void {
    $booking = $this->pair->committed(fn (): Booking => Q::inLine());
    $this->pair->committed(fn () => DB::table('duty_shift_members')->where('doctor_id', $this->two->id)->update(['last_assigned_at' => now()]));
    // The runner takes doctor One, the supervisor doctor Two: only the entry says who came first.
    $hand = fn (): string => wp12b_g_by_hand($this, $booking, $this->two);
    $runner = function (): string {
        Q::tick();

        return 'ran';
    };
    $answer = $this->pair->raceThenAgain($level, $handFirst ? $hand : $runner, $handFirst ? $runner : $hand);

    expect(wp12b_g_rows($this))->toBe([['offered', $handFirst ? $this->two->id : $this->one->id]])
        ->and($answer['error'])->toBe($handFirst ? null : 'not_waiting_any_more');
})->with(RacePair::LEVELS)->with(['by hand first' => [true], 'the runner first' => [false]]);

it('R10: by hand against the runner, two patients and one doctor: one offer', function (string $level, bool $handFirst): void {
    wp12b_g_only($this, $this->one);
    [$first, $second] = $this->pair->committed(function (): array {
        $first = Q::inLine();
        $this->clock->advance('1 second');

        return [$first, Q::inLine()];
    });
    // The runner goes for the first in line, the supervisor for the second.
    $hand = fn (): string => wp12b_g_by_hand($this, $second, $this->one);
    $runner = function (): string {
        Q::tick();

        return 'ran';
    };
    $answer = $this->pair->raceThenAgain($level, $handFirst ? $hand : $runner, $handFirst ? $runner : $hand);

    expect(wp12b_g_rows($this))->toBe($handFirst ? [['waiting', null], ['offered', $this->one->id]] : [['offered', $this->one->id], ['waiting', null]])
        ->and($answer['error'])->toBe($handFirst ? null : 'doctor_not_free');
})->with(RacePair::LEVELS)->with(['by hand first' => [true], 'the runner first' => [false]]);

it('R10: two supervisors give one doctor two patients: one offer', function (string $level): void {
    wp12b_g_only($this, $this->one);
    [$first, $second] = $this->pair->committed(function (): array {
        $first = Q::inLine();
        $this->clock->advance('1 second');

        return [$first, Q::inLine()];
    });
    $answer = $this->pair->raceThenAgain($level, fn (): string => wp12b_g_by_hand($this, $second, $this->one), fn (): string => wp12b_g_by_hand($this, $first, $this->one));

    expect(wp12b_g_rows($this))->toBe([['waiting', null], ['offered', $this->one->id]])->and($answer['error'])->toBe('doctor_not_free')->and($answer['waited'])->toBeTrue();
})->with(RacePair::LEVELS);

it('gives no patient by hand to a doctor who switches off at that moment', function (string $level): void {
    wp12b_g_only($this, $this->one);
    $booking = $this->pair->committed(fn (): Booking => Q::inLine());
    $off = fn (): string => app(SetDutyStatus::class)->handle(Q::login($this->one), DutyAvailability::Off)->availability;
    $answer = $this->pair->raceThenAgain($level, $off, fn (): string => wp12b_g_by_hand($this, $booking, $this->one));

    expect(wp12b_g_rows($this))->toBe([['waiting', null]])->and($answer['error'])->toBe('doctor_not_free')->and($answer['waited'])->toBeTrue();
})->with(RacePair::LEVELS);

it('a no against the end of the seconds is one of the two', function (string $level, bool $noFirst): void {
    wp12b_g_only($this, $this->one);
    $booking = $this->pair->committed(fn (): Booking => Q::inLine());
    $this->pair->committed(fn () => Q::tick());
    $no = function () use ($booking): string {
        app(DeclineOffer::class)->handle(Q::login($this->one), Q::entry($booking)->id);

        return 'declined';
    };
    $over = function (): string {
        $this->clock->advance('31 seconds');
        Q::tick();

        return 'ran';
    };
    $answer = $this->pair->raceThenAgain($level, $noFirst ? $no : $over, $noFirst ? $over : $no);

    // A no keeps the doctor there and is remembered; no answer sends the doctor away and is not.
    expect($this->pair->on(fn (): array => [Q::entry($booking)->status, Q::entry($booking)->declined_doctor_ids, Q::seat($this->shift, $this->one)]))
        ->toBe($noFirst ? ['waiting', [$this->one->id], 'available'] : ['waiting', [], 'away'])
        ->and($answer['error'])->toBe($noFirst ? null : 'offer_expired')->and($answer['waited'])->toBeTrue();
})->with(RacePair::LEVELS)->with(['the no first' => [true], 'the clock first' => [false]]);

it('a no against the own yes, pressed at one moment, is one of the two', function (string $level, bool $noFirst): void {
    wp12b_g_only($this, $this->one);
    $booking = $this->pair->committed(fn (): Booking => Q::inLine());
    $this->pair->committed(fn () => Q::tick());
    $no = function () use ($booking): string {
        app(DeclineOffer::class)->handle(Q::login($this->one), Q::entry($booking)->id);

        return 'declined';
    };
    $yes = fn (): string => app(AcceptOffer::class)->handle(Q::login($this->one), Q::entry($booking)->id)->status;
    $answer = $this->pair->raceThenAgain($level, $noFirst ? $no : $yes, $noFirst ? $yes : $no);

    expect($this->pair->on(fn (): array => [Q::state($booking)[0], Q::entry($booking)->status, Q::seat($this->shift, $this->one)]))
        ->toBe($noFirst ? ['in_queue', 'waiting', 'available'] : ['assigned', 'assigned', 'busy'])
        ->and($answer['error'])->toBe('offer_expired');
})->with(RacePair::LEVELS)->with(['the no first' => [true], 'the yes first' => [false]]);
