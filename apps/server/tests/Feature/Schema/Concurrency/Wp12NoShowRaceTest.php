<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\PermissionLookup;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Booking\Actions\Booking\CancelBooking;
use App\Modules\Booking\Actions\Queue\AcceptOffer;
use App\Modules\Booking\Contracts\Presence;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Policies\BookingPolicy;
use App\Modules\Booking\Support\BookingPermissions;
use App\Modules\Booking\Support\CancelBy;
use App\Modules\Booking\Support\PatientLine;
use App\Modules\Payments\Contracts\BookingDebts;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\NoShowFixtures as N;
use Tests\Support\QueueFixtures as Q;
use Tests\Support\RacePair;
use Tests\Support\RosterFixtures;

/*
 * The no-show against whoever acts at the same moment (plan-WP-12 "Races", plan-WP-13 M7): two connections that commit, at READ
 * COMMITTED and at REPEATABLE READ, ordered by the database and never by a pause (RacePair). One end, one debt, one record, whatever wins.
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
            return [BookingPermissions::OFFER_ANSWER, BookingPermissions::NO_SHOW_OVERRIDE, BookingPermissions::READ_OFFICE];
        }
    });
    $this->pair->committed(fn () => BookingFixtures::shop());
    // Without the words of a notice every booking would report a fault of its own.
    $this->pair->committed(fn () => (new NotificationTemplateSeeder)->run());
    // The clock reports what fails and goes on. Here every report is an error of its side: whoever comes second at REPEATABLE READ has to do
    // the work once more, and with the locks in place nobody runs into the guard that a changed row has besides them.
    Exceptions::fake()->throwOnReport();
});

afterEach(function (): void {
    $this->pair->down();
});

/** An instant patient whom doctor One said yes to; the minutes are over. @return array{0: Booking, 1: array<int, mixed>, 2: mixed} */
function wp12b_h_taken(object $test, string $over): array
{
    [$one, $two, $shift] = $test->pair->committed(function (): array {
        $doctors = [RosterFixtures::doctor(name: 'One'), RosterFixtures::doctor(name: 'Two')];
        $shift = Q::shift(...$doctors);
        Q::seats($shift, 'off', $doctors[1]);

        return [...$doctors, $shift];
    });
    $booking = $test->pair->committed(fn (): Booking => Q::inLine());
    $test->pair->committed(fn () => Q::tick());
    $test->pair->committed(fn () => Q::taken($booking, $one));
    $test->clock->advance($over);

    return [$booking, [$one, $two], $shift];
}

/** @return array{0: string, 1: string|null, 2: int} the state, the debt and how many records */
function wp12b_h_now(object $test, Booking $booking): array
{
    return $test->pair->on(fn (): array => [...N::state($booking), DB::table('no_show_records')->where('booking_id', $booking->id)->count()]);
}

/** A booked time that is paid, ten minutes after its start. @return array{0: Booking, 1: User} */
function wp12b_h_booked(object $test): array
{
    [$booking, $office] = $test->pair->committed(function (): array {
        [$user, $person] = BookingFixtures::patient();

        return [MyBookingFixtures::paid($user, $person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00')), User::factory()->kind('staff')->create()];
    });
    $test->clock->set($booking->scheduled_start->addMinutes(10));

    return [$booking, $office];
}

it('against the patient who leaves the line: one end and one debt', function (string $level, bool $leaveFirst): void {
    [$booking, [$one], $shift] = wp12b_h_taken($this, '10 minutes');
    N::presence(Presence::PatientMissing);
    $leave = fn (): string => app(CancelBooking::class)->handle($booking->id, CancelBy::leave(User::query()->findOrFail($booking->booked_by_user_id), 5000, null))->status;
    $answer = $this->pair->raceThenAgain($level, $leaveFirst ? $leave : fn () => N::check(), $leaveFirst ? fn () => N::check() : $leave);

    expect($answer['waited'])->toBeTrue()->and($answer['error'])->toBe($leaveFirst ? null : 'not_open_any_more')
        ->and(wp12b_h_now($this, $booking))->toBe($leaveFirst ? ['cancelled', 'queue_left 5000', 0] : ['no_show_patient', 'patient_no_show 0', 1])
        ->and($this->pair->on(fn (): string => Q::seat($shift, $one)))->toBe('available');
})->with(RacePair::LEVELS)->with(['the patient first' => [true], 'the clock first' => [false]]);

it('against the next doctor who said yes a moment ago: that yes stands', function (string $level): void {
    [$booking, [$one, $two], $shift] = wp12b_h_taken($this, '6 minutes');
    N::presence(Presence::DoctorMissing);
    $answer = $this->pair->raceThenAgain($level, function () use ($booking, $two, $shift): void {
        // The supervisor puts the patient back, and doctor Two takes the offer: all of it before the clock gets the rows.
        app(PatientLine::class)->backInLine($booking->id, 'supervisor', 30);
        Q::seats($shift, 'available', $two);
        Q::tick();
        app(AcceptOffer::class)->handle(Q::login($two), Q::entry($booking)->id);
    }, fn () => N::check());

    expect($answer['waited'])->toBeTrue()->and($answer['error'])->toBeNull()
        ->and($this->pair->on(fn (): array => [Q::state($booking)[1], Q::entry($booking)->assigned_doctor_id, Q::seat($shift, $two), Q::seat($shift, $one)]))
        ->toBe(['assigned', $two->id, 'busy', 'away']);
})->with(RacePair::LEVELS);

it('against a cancel of the office: one end and one debt', function (string $level, bool $cancelFirst): void {
    [$booking, $office] = wp12b_h_booked($this);
    N::presence(Presence::DoctorMissing);
    $version = $this->pair->on(fn (): string => MyBookingFixtures::version($booking->id));
    $cancel = fn (): string => app(CancelBooking::class)->handle($booking->id, CancelBy::office($office, false, 0, 'The patient called us.', $version))->status;
    $answer = $this->pair->raceThenAgain($level, $cancelFirst ? $cancel : fn () => N::check(), $cancelFirst ? fn () => N::check() : $cancel);

    expect($answer['waited'])->toBeTrue()
        ->and(wp12b_h_now($this, $booking))->toBe($cancelFirst ? ['cancelled', 'office_cancel 0', 0] : ['no_show_doctor', 'doctor_no_show 10000', 1]);
    $cancelFirst ? expect($answer['error'])->toBeNull() : expect($answer['error'])->toContain('StaleWrite');
})->with(RacePair::LEVELS)->with(['the office first' => [true], 'the clock first' => [false]]);

it('against another clock: one record', function (string $level): void {
    [$booking] = wp12b_h_booked($this);
    N::presence(Presence::DoctorMissing);
    $answer = $this->pair->raceThenAgain($level, fn () => N::check(), fn () => N::check());
    expect($answer['waited'])->toBeTrue()->and($answer['error'])->toBeNull()->and(wp12b_h_now($this, $booking))->toBe(['no_show_doctor', 'doctor_no_show 10000', 1]);
})->with(RacePair::LEVELS);

it('M7: overruled while the money is settled: the share under the lock is paid, or it is too late', function (string $level, bool $overruleFirst): void {
    [$booking, $office] = wp12b_h_booked($this);
    N::presence(Presence::PatientMissing);
    $this->pair->on(fn () => N::check());
    // The role is not what is raced.
    app()->instance(BookingPolicy::class, new class
    {
        public function readOffice(): bool
        {
            return true;
        }
    });
    $overrule = function () use ($office, $booking): string {
        N::overrule($office, $booking, 'patient', 5000);

        return 'overruled';
    };
    // What the money does to the booking: it reads the share under the lock and puts its stamp there. MyBookingFixtures pays no basket.
    $settle = fn (): int => DB::transaction(function () use ($booking): int {
        $debts = app(BookingDebts::class);
        $debt = $debts->lock($booking->id);
        $debts->settled($booking->id);

        return (int) $debt?->refundBp;
    }, 3);
    $answer = $this->pair->raceThenAgain($level, $overruleFirst ? $overrule : $settle, $overruleFirst ? $settle : $overrule);

    expect($answer)->toBe($overruleFirst ? ['waited' => true, 'value' => 5000, 'error' => null] : ['waited' => true, 'value' => null, 'error' => 'no_show_settled'])
        ->and(wp12b_h_now($this, $booking)[1])->toBe($overruleFirst ? 'patient_no_show 5000' : 'patient_no_show 0');
})->with(RacePair::LEVELS)->with(['overruled first' => [true], 'the money first' => [false]]);
