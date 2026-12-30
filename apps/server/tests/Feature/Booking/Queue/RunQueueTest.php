<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Accounts\Models\Person;
use App\Modules\Booking\Events\OfferChanged;
use App\Modules\Booking\Support\QueuePulse;
use App\Modules\Booking\Support\QueueRunnerCheck;
use App\Modules\Doctors\Models\Doctor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BookingFixtures;
use Tests\Support\QueueFixtures as Q;
use Tests\Support\RosterFixtures;

/* The runner of "a doctor now" (plan-WP-12 decision 38): who gets which patient, and what becomes of whoever nobody takes. */

beforeEach(function (): void {
    Queue::fake();
    $this->clock = Q::boot();
});

it('offers the first in line to the doctor who had no offer for the longest time', function (): void {
    [$one, $two] = [RosterFixtures::doctor(name: 'One'), RosterFixtures::doctor(name: 'Two')];
    $shift = Q::shift($one, $two);
    DB::table('duty_shift_members')->where('doctor_id', $one->id)->update(['last_assigned_at' => now()->subMinutes(5)]);
    $first = Q::inLine();
    $this->clock->advance('10 seconds');
    $second = Q::inLine();
    $this->clock->advance('10 seconds');
    $third = Q::inLine();

    Event::fake([OfferChanged::class]);
    Q::tick();

    expect(Q::entry($first))->offered_doctor_id->toBe($two->id)->status->toBe('offered')->duty_shift_id->toBe($shift->id)
        ->and((int) now()->diffInSeconds(Q::entry($first)->offer_expires_at))->toBe(30)
        ->and(Q::entry($second)->offered_doctor_id)->toBe($one->id)
        ->and(Q::entry($third)->status)->toBe('waiting');
    Event::assertDispatchedTimes(OfferChanged::class, 2);

    // Both doctors hold an offer: nothing more happens.
    Q::tick();
    expect(Q::entry($third)->status)->toBe('waiting');
});

it('puts a patient with a danger sign first', function (): void {
    Q::shift(RosterFixtures::doctor());
    $calm = Q::inLine();
    $this->clock->advance('1 minute');
    $urgent = Q::inLine(isUrgent: true);
    Q::tick();

    expect(Q::entry($urgent))->status->toBe('offered')->priority->toBe(10)
        ->and(Q::entry($calm))->status->toBe('waiting')->priority->toBe(0);
});

it('switches a doctor off who does not answer, and asks the next one', function (): void {
    [$one, $two] = [RosterFixtures::doctor(), RosterFixtures::doctor()];
    $shift = Q::shift($one, $two);
    $booking = Q::inLine();
    Q::tick();
    $first = Q::entry($booking)->offered_doctor_id === $one->id ? $one : $two;
    $second = $first === $one ? $two : $one;

    $this->clock->advance('29 seconds');
    Q::tick();
    expect(Q::entry($booking)->offered_doctor_id)->toBe($first->id);

    $this->clock->advance('1 second');
    Q::tick();
    expect(Q::seat($shift, $first))->toBe('away')
        ->and(Q::entry($booking))->status->toBe('offered')->offered_doctor_id->toBe($second->id);
});

it('takes the offer back at once from a doctor who switches off, and leaves the switch alone', function (): void {
    $doctor = RosterFixtures::doctor();
    $shift = Q::shift($doctor);
    $booking = Q::inLine();
    Q::tick();
    Q::seats($shift, 'off');
    Q::tick();

    expect(Q::entry($booking))->status->toBe('waiting')->offered_doctor_id->toBeNull()->and(Q::seat($shift, $doctor))->toBe('off');
});

it('goes past a patient whom no free doctor may take', function (): void {
    $doctor = RosterFixtures::doctor();
    Q::shift($doctor);
    $refused = Q::inLine();
    DB::table('queue_entries')->where('booking_id', $refused->id)->update(['declined_doctor_ids' => "{{$doctor->id}}"]);
    $this->clock->advance('10 seconds');
    $next = Q::inLine();
    Q::tick();

    expect(Q::entry($refused)->status)->toBe('waiting')->and(Q::entry($next)->offered_doctor_id)->toBe($doctor->id)
        ->and(Q::told('staff.queue_nobody_left'))->toBe(1);
    Q::tick();
    expect(Q::told('staff.queue_nobody_left'))->toBe(1);
});

describe('never to the own side', function (): void {
    beforeEach(function (): void {
        $this->doctor = RosterFixtures::doctor();
        Q::shift($this->doctor);
        // With a real number: the factory login has none, and two empty numbers are not the same number.
        [$this->user, $this->person] = BookingFixtures::signedUp();
    });

    function w12b_sameNumber(Doctor $doctor, User $patient): void
    {
        DB::statement('UPDATE users SET phone_hash = p.phone_hash, phone_enc = p.phone_enc FROM users p WHERE p.id = ? AND users.id = ?', [$patient->id, $doctor->user_id]);
        expect(DB::table('users')->where('id', $doctor->user_id)->whereNotNull('phone_hash')->exists())->toBeTrue();
    }

    /** Nobody may take this patient, and the supervisor hears it. */
    function w12b_isNeverOffered(object $test, ?User $booker = null, ?Person $person = null): void
    {
        $booking = Q::paid(Q::unpaid($booker ?? $test->user, $person ?? $test->person));
        Q::tick();
        expect(Q::entry($booking)->status)->toBe('waiting')->and(Q::told('staff.queue_nobody_left'))->toBe(1);
    }

    it('not to a doctor who booked', fn () => w12b_isNeverOffered($this, Q::login($this->doctor)));

    // A doctor has a patient login of their own, with the same number: persons.user_id takes no other login.
    it('not to a doctor whose patient login, with the same number, is the patient', function (string $status): void {
        w12b_sameNumber($this->doctor, $this->user);
        DB::table('users')->where('id', $this->user->id)->update(['status' => $status, 'closed_at' => $status === 'closed' ? now() : null]);
        w12b_isNeverOffered($this);
    })->with(['active', 'closed']);

    it('not to a doctor of the same family', function (): void {
        w12b_sameNumber($this->doctor, $this->user);
        w12b_isNeverOffered($this, null, BookingFixtures::child($this->person));
    });

    it('not to a doctor who cares for the patient', function (): void {
        w12b_sameNumber($this->doctor, BookingFixtures::caregiver($this->person, ['bookings']));
        w12b_isNeverOffered($this);
    });

    it('but to a doctor who was shown a paper of the patient as a doctor', function (): void {
        AccessGrant::factory()->create(['person_id' => $this->person->id, 'grantee_type' => 'doctor', 'grantee_id' => $this->doctor->id, 'scope' => 'prescriptions',
            'source' => 'doctor_share', 'valid_from' => now()->subMinute(), 'valid_until' => now()->addDay(), 'granted_by' => $this->user->id]);
        $booking = Q::paid(Q::unpaid($this->user, $this->person));
        Q::tick();
        expect(Q::entry($booking)->offered_doctor_id)->toBe($this->doctor->id);
    });
});

it('ends a wait that is over and owes everything', function (): void {
    $doctor = RosterFixtures::doctor();
    $shift = Q::shift($doctor);
    Q::seats($shift, 'away');
    $booking = Q::inLine();
    $minutes = (int) now()->diffInMinutes(Q::entry($booking)->max_wait_until);

    $this->clock->advance(($minutes * 60 - 1).' seconds');
    Q::tick();
    expect(Q::state($booking))->toBe(['in_queue', 'waiting', null, 'waiting']);

    $this->clock->advance('1 second');
    Q::tick();
    expect(Q::state($booking))->toBe(['cancelled', 'timed_out', 'instant_queue_timeout 10000', 'cancelled'])->and(Q::told('booking.queue_nobody'))->toBe(1);
});

it('sends everybody home at once when no shift runs any more', function (): void {
    Q::shift(RosterFixtures::doctor());
    [$offered, $waiting] = [Q::inLine(), Q::inLine()];
    Q::tick();
    DB::table('duty_shifts')->update(['ends_at' => now()]);
    Q::tick();

    expect(Q::state($offered))->toBe(['cancelled', 'timed_out', 'instant_queue_timeout 10000', 'cancelled'])
        ->and(Q::state($waiting))->toBe(['cancelled', 'timed_out', 'instant_queue_timeout 10000', 'cancelled']);
});

it('puts the patient back to the front when the doctor goes after the yes', function (): void {
    [$one, $two] = [RosterFixtures::doctor(), RosterFixtures::doctor()];
    $shift = Q::shift($one);
    $booking = Q::inLine();
    $since = Q::entry($booking)->entered_at;
    Q::tick();
    Q::taken($booking, $one);
    expect(Q::state($booking))->toBe(['assigned', 'assigned', null, 'waiting']);

    $this->clock->advance('19 minutes');
    Q::seats($shift, 'off');
    Q::tick();

    $entry = Q::entry($booking);
    expect(Q::state($booking))->toBe(['in_queue', 'waiting', null, 'waiting'])
        ->and($booking->refresh()->doctor_id)->toBeNull()
        ->and(DB::table('consults')->where('booking_id', $booking->id)->value('doctor_id'))->toBeNull()
        ->and($entry->entered_at->equalTo($since))->toBeTrue()
        ->and(now()->diffInSeconds($entry->max_wait_until))->toBeGreaterThanOrEqual(90)
        ->and(Q::seat($shift, $one))->toBe('off');
});

it('tells the supervisor and the office once when patients wait and nobody is there, and again the next time', function (): void {
    $doctor = RosterFixtures::doctor();
    $shift = Q::shift($doctor);
    Q::seats($shift, 'away');
    Q::inLine();
    Q::tick();
    Q::tick();
    Q::inLine();
    Q::tick();
    expect(Q::told('staff.queue_nobody_there'))->toBe(1);

    Q::seats($shift, 'available');
    $this->clock->advance('10 seconds');
    Q::tick();
    Q::seats($shift, 'off');
    $this->clock->advance('10 seconds');
    Q::tick();
    expect(Q::told('staff.queue_nobody_there'))->toBe(2);
});

it('goes on with the next patient when one row is broken', function (): void {
    $shift = Q::shift(RosterFixtures::doctor());
    Q::seats($shift, 'away');
    [$broken, $next] = [Q::inLine(), Q::inLine()];
    DB::table('bookings')->where('id', $broken->id)->update(['rules' => '{}']);
    DB::table('queue_entries')->where('booking_id', $next->id)->update(['max_wait_until' => DB::raw("max_wait_until + interval '1 second'")]);
    $this->clock->advance('2 hours');
    Q::tick();

    expect(Q::entry($broken)->status)->toBe('waiting')->and(Q::entry($next)->status)->toBe('timed_out');
});

it('is red on the health page when nobody has looked for a minute while a shift runs', function (): void {
    $check = app(QueueRunnerCheck::class);
    $check->run();
    Q::shift(RosterFixtures::doctor());
    expect(fn () => $check->run())->toThrow(RuntimeException::class);
    app(QueuePulse::class)->beat();
    $check->run();
    $this->clock->advance('61 seconds');
    expect(fn () => $check->run())->toThrow(RuntimeException::class);
});
