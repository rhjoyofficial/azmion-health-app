<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Actions\Support\SyncPatientSideRoles;
use App\Modules\Accounts\Models\Person;
use App\Modules\Booking\Actions\Booking\ConfirmBooking;
use App\Modules\Booking\Actions\Booking\GiveBookingConsent;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\PaidBy;
use App\Modules\Calls\Actions\Room\AskToken;
use App\Modules\Calls\Actions\Room\StartCall;
use App\Modules\Calls\Jobs\DecideOverdueJob;
use App\Modules\Calls\Jobs\LookAtRoomsJob;
use App\Modules\Calls\Jobs\RingJob;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Support\CallPlace;
use App\Modules\DoctorPortal\Models\BookingIntervention;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Support\SlotDesk;
use Database\Seeders\Foundation\PermissionCatalogueSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/**
 * One booked, paid and agreed consult at one o'clock in Dhaka, its doctor, its patient, and a call server that does as it is told
 * (plan-WP-16). Everything goes through the real Actions; only the call server is a stand-in.
 */
final class CallScene
{
    public const string AT = '2027-01-15 13:00';

    /** When it was booked: a time that begins sooner than a hold lasts cannot be booked any more. */
    private const string BOOKED = '2027-01-15 06:00:00';

    private const string DOOR_OPENS = '2027-01-15 06:50:00';

    private function __construct(
        public readonly TestClock $clock,
        public readonly FakeCallServer $server,
        public readonly User $patient,
        public readonly Person $person,
        public readonly Doctor $doctor,
        public readonly User $doctorLogin,
        public readonly string $bookingId,
        public readonly string $consultId,
        private readonly string $at = self::AT,
        public readonly ?DutyShift $shift = null,
    ) {}

    /** The world, and the consult. The clock stands ten minutes before the start. */
    public static function booked(bool $agreed = true, bool $child = false): self
    {
        $clock = self::world();
        [$patient, $person] = BookingFixtures::signedUp();
        if ($child) {
            $person = BookingFixtures::child($person);
            PeopleFixtures::sync(Person::query()->where('user_id', $patient->id)->sole());
        }

        return self::consult($clock, FakeCallServer::bind(), $patient, $person, $agreed);
    }

    /**
     * A patient of "a doctor now" (plan-WP-12b), at noon: paid, agreed, and taken by the one duty doctor who is there. There is no slot,
     * and the start is the yes of the doctor. $taken = false: nobody has said yes yet.
     */
    public static function fromTheLine(bool $taken = true): self
    {
        $clock = QueueFixtures::boot();
        MessageFixtures::setting('calls.enabled', true);
        [$patient, $person] = BookingFixtures::signedUp();

        return self::lined($clock, FakeCallServer::bind(), $patient, $person, $taken);
    }

    /** The same with rows that commit, as inARace(). */
    public static function lineInARace(RacePair $pair, bool $taken = true): self
    {
        Queue::fake();

        return $pair->committed(static function () use ($taken): self {
            $clock = QueueFixtures::boot();
            MessageFixtures::setting('calls.enabled', true);
            [$patient, $person] = BookingFixtures::patient();

            return self::lined($clock, FakeCallServer::bind(), $patient, $person, $taken);
        });
    }

    private static function lined(TestClock $clock, FakeCallServer $server, User $patient, Person $person, bool $taken): self
    {
        $doctor = RosterFixtures::doctor(['DUT'], 'Farhana Haque');
        $shift = QueueFixtures::shift($doctor);
        $booking = QueueFixtures::unpaid($patient, $person);
        app()->forgetScopedInstances();
        app(GiveBookingConsent::class)->handle($patient, $person->id, $booking->id, 1, 'en');
        QueueFixtures::paid($booking);
        QueueFixtures::tick();
        if ($taken) {
            QueueFixtures::taken($booking, $doctor);
        }
        app()->forgetScopedInstances();

        return new self($clock, $server, $patient->refresh(), $person->refresh(), $doctor, RosterFixtures::login($doctor), $booking->id,
            (string) DB::table('consults')->where('booking_id', $booking->id)->value('id'), '2027-01-15 12:00', $shift);
    }

    /** A second consult of other people beside this one, on the same call server. */
    public function another(): self
    {
        $now = $this->clock->now();
        $this->clock->set(self::BOOKED);
        [$patient, $person] = BookingFixtures::signedUp();
        $scene = self::consult($this->clock, $this->server, $patient, $person, true);
        $this->clock->set($now);

        return $scene;
    }

    /** The consult of other people with the SAME doctor just before this one. */
    public function before(string $at = '2027-01-15 12:30'): self
    {
        $now = $this->clock->now();
        $this->clock->set(self::BOOKED);
        [$patient, $person] = BookingFixtures::signedUp();
        $scene = self::consult($this->clock, $this->server, $patient, $person, true, $this->doctor, $at);
        $this->clock->set($now);

        return $scene;
    }

    /** The jobs run on until this moment in Dhaka. */
    public function until(string $at): self
    {
        return $this->run((int) $this->clock->now()->diffInSeconds(CalendarFixtures::at($at)));
    }

    public static function world(string $at = self::BOOKED): TestClock
    {
        $clock = FlowsFixtures::boot($at);
        BookingFixtures::shop();
        MessageFixtures::setting('calls.enabled', true);

        return $clock;
    }

    /**
     * The same scene with rows that commit, for two connections (RacePair). Its jobs are called by hand: the queue is a fake one.
     * Whoever uses it calls afterTheRace() before `$pair->down()`.
     */
    public static function inARace(RacePair $pair, bool $child = false): self
    {
        $clock = TestClock::install(self::BOOKED);
        Queue::fake();

        return $pair->committed(static function () use ($clock, $child): self {
            // Who may do what: a race sees only what was committed, and leans on no other test for it.
            (new PermissionCatalogueSeeder)->run();
            BookingFixtures::shop();
            MessageFixtures::setting('calls.enabled', true);
            [$patient, $person] = BookingFixtures::patient();

            $for = $child ? BookingFixtures::child($person) : $person;
            // The key of whoever acts for a child.
            app(SyncPatientSideRoles::class)->handle($patient);

            return self::consult($clock, FakeCallServer::bind(), $patient, $for, true);
        });
    }

    /** What RacePair cannot find: rows without an id of their own, and the switch. */
    public static function afterTheRace(RacePair $pair): void
    {
        $pair->committed(static function (): void {
            DB::table('call_look_state')->delete();
            DB::table('user_two_factor')->where('created_at', '>=', now()->subYears(5))->whereIn('user_id', DB::table('doctors')->select('user_id'))->delete();
            MessageFixtures::setting('calls.enabled', false);
        });
    }

    private static function consult(TestClock $clock, FakeCallServer $server, User $patient, Person $person, bool $agreed, ?Doctor $known = null, string $at = self::AT): self
    {
        $doctor = $known ?? RosterFixtures::doctor(['DUT'], 'Farhana Haque');
        app()->forgetScopedInstances();
        $booking = BookingFixtures::held($patient, $person->id, BookingFixtures::slot($doctor->id, $at));
        if ($agreed) {
            app(GiveBookingConsent::class)->handle($patient, $person->id, $booking->id, 1, 'en');
        }
        app(ConfirmBooking::class)->handle($booking->id, PaidBy::free(), $patient);
        $clock->set(self::DOOR_OPENS);
        app()->forgetScopedInstances();

        return new self($clock, $server, $patient->refresh(), $person->refresh(), $doctor,
            $known === null ? RosterFixtures::login($doctor) : User::query()->findOrFail($doctor->user_id), $booking->id,
            (string) DB::table('consults')->where('booking_id', $booking->id)->value('id'), $at);
    }

    /** This person's browser asks for a place and comes in. */
    public function enter(User $user, bool $sends = true): CallPlace
    {
        app()->forgetScopedInstances();
        $place = app(AskToken::class)->handle($user, $this->consultId);
        $room = $this->session()->livekit_room;
        $this->server->join($room, $this->place($user)->livekit_identity, sound: $sends, picture: $sends);

        return $place;
    }

    /** Another doctor takes the consult over, as WP-19 will do it: a time of their own, and the yes of the patient is asked again. */
    public function passTo(Doctor $next): void
    {
        DB::transaction(function () use ($next): void {
            $slots = app(SlotDesk::class);
            $old = (string) $this->bookingRow()->slot_id;
            $new = BookingFixtures::slot($next->id, self::AT);
            BookingIntervention::factory()->pass(BookingFixtures::FEE, BookingFixtures::FEE)->create([
                'booking_id' => $this->bookingId, 'new_doctor_id' => $next->id, 'created_at' => $this->clock->now(), 'updated_at' => $this->clock->now(),
            ]);
            DB::table('bookings')->where('id', $this->bookingId)->update(['status' => 'rescheduled']);
            $slots->free($old);
            DB::table('slots')->where('id', $new)->update(['status' => 'held', 'hold_expires_at' => CalendarFixtures::at(self::AT)]);
            DB::table('bookings')->where('id', $this->bookingId)->update(['slot_id' => $new, 'doctor_id' => $next->id, 'status' => 'confirmed']);
            $slots->take($new, $this->bookingId);
            DB::table('consults')->where('id', $this->consultId)->update(['doctor_id' => $next->id, 'consent_record_id' => null]);
        });
        // Nobody reads of the new doctor and says yes in the same moment, and a yes that is not later than the pass does not count.
        $this->clock->advance('1 second');
        app()->forgetScopedInstances();
    }

    /** The doctor is a patient too, with that login: the same phone number (plan-WP-12 decision 50). */
    public function doctorIsAlso(User $login): void
    {
        DB::statement('UPDATE users SET phone_hash = p.phone_hash, phone_enc = p.phone_enc FROM users p WHERE p.id = ? AND users.id = ?', [$login->id, $this->doctorLogin->id]);
        app()->forgetScopedInstances();
    }

    /** The browser of this person is gone from the call server. */
    public function drop(User $user): void
    {
        $this->server->leave($this->session()->livekit_room, $this->place($user)->livekit_identity);
    }

    /** What the scheduler does: a look every 15 seconds, the bell and the overdue ones every minute. */
    public function run(int $seconds): self
    {
        for ($left = $seconds; $left > 0; $left -= 15) {
            $this->clock->advance(min(15, $left).' seconds');
            $this->look();
        }

        return $this;
    }

    /** One round of the jobs at this moment. */
    public function look(): void
    {
        app()->forgetScopedInstances();
        LookAtRoomsJob::dispatchSync();
        RingJob::dispatchSync();
        DecideOverdueJob::dispatchSync();
    }

    public function start(): void
    {
        app()->forgetScopedInstances();
        app(StartCall::class)->handle($this->doctorLogin, $this->consultId);
    }

    /** Both are in, the doctor has started, the gate is open; $talked: and so many seconds have gone by. */
    public function talking(int $talked = 0): self
    {
        $this->clock->set(CalendarFixtures::at($this->at));
        $this->enter($this->doctorLogin);
        $this->enter($this->patient);
        $this->run(15);
        $this->clock->advance('1 second');
        $this->start();
        if ($this->session()->gate_opened_at === null) {
            $this->run(15);
        }

        return $talked === 0 ? $this : $this->run($talked);
    }

    /** The newest try. */
    public function session(): CallSession
    {
        return CallSession::query()->where('consult_id', $this->consultId)->orderByDesc('attempt_no')->firstOrFail();
    }

    public function consultRow(): Consult
    {
        return Consult::query()->findOrFail($this->consultId);
    }

    public function bookingRow(): Booking
    {
        return Booking::query()->findOrFail($this->bookingId);
    }

    public function place(User $user): CallParticipant
    {
        return CallParticipant::query()->where('call_session_id', $this->session()->id)->where('user_id', $user->id)->firstOrFail();
    }

    /** @return array{0: string, 1: string|null, 2: string, 3: string|null} consult, its outcome, booking, decision of the newest try */
    public function state(): array
    {
        $consult = $this->consultRow();

        return [$consult->status, $consult->service_outcome, $this->bookingRow()->status, CallSession::query()->where('consult_id', $this->consultId)->orderByDesc('attempt_no')->value('decision')];
    }
}
