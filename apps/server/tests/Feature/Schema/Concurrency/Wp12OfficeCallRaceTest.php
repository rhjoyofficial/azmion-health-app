<?php

declare(strict_types=1);

use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Booking\Actions\Office\NoteCall;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\RacePair;

/*
 * Two members of staff press "called" at the same moment (plan-WP-12 decision 31), and one presses it while the booking ends.
 * Two connections that commit, at both levels; at REPEATABLE READ the loser does its work once more (RacePair).
 */

beforeEach(function (): void {
    TestClock::install('2027-01-15 06:00:00');
    Queue::fake();
    $this->pair = new RacePair;
    [$this->booking, $this->one, $this->two] = $this->pair->committed(function (): array {
        [$user, $person] = BookingFixtures::patient();
        $booking = OfficeFixtures::row($person->id, $user->id, CalendarFixtures::doctor(), 'confirmed', '2027-01-17 09:00');
        OfficeFixtures::leave($booking);

        return [$booking->id, User::factory()->kind('staff')->create(), User::factory()->kind('staff')->create()];
    });
    $this->note = function (User $staff): string {
        app(NoteCall::class)->handle($staff, $this->booking);

        return (string) DB::table('bookings')->where('id', $this->booking)->value('doctor_out_called_by');
    };
    $this->audits = fn (): int => $this->pair->on(fn (): int => DB::table('audit_logs')->where('action', 'booking.office_called')->where('subject_id', $this->booking)->count());
});

afterEach(function (): void {
    $this->pair->down();
});

it('keeps the first of two calls, and writes one line', function (string $level): void {
    $answer = $this->pair->raceThenAgain($level, fn (): string => ($this->note)($this->one), fn (): string => ($this->note)($this->two));

    expect($answer)->toBe(['waited' => true, 'value' => $this->one->id, 'error' => null])->and(($this->audits)())->toBe(1);
})->with(RacePair::LEVELS);

it('notes no call on a booking that ended a moment before', function (string $level): void {
    $answer = $this->pair->raceThenAgain($level,
        fn (): int => DB::table('bookings')->where('id', $this->booking)->update(['status' => 'cancelled', 'cancelled_at' => now()]),
        fn (): string => ($this->note)($this->two));

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'called_not_needed'])->and(($this->audits)())->toBe(0);
})->with(RacePair::LEVELS);
