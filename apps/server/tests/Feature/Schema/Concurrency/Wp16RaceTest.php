<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\PermissionLookup;
use App\Models\User;
use App\Modules\Accounts\Support\AccountPermissions;
use App\Modules\Booking\Actions\Booking\CancelBooking;
use App\Modules\Booking\Contracts\CallPresence;
use App\Modules\Booking\Contracts\Presence;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\CancelBy;
use App\Modules\Calls\Actions\MoveConsult;
use App\Modules\Calls\Actions\Room\AnswerEnough;
use App\Modules\Calls\Actions\Room\AskToken;
use App\Modules\Calls\Actions\Room\CallAgain;
use App\Modules\Calls\Actions\Room\DecideOverdue;
use App\Modules\Calls\Actions\Room\EndCall;
use App\Modules\Calls\Actions\Room\KeepTheLook;
use App\Modules\Calls\Actions\Room\LookAtRoom;
use App\Modules\Calls\Actions\Room\OpenGate;
use App\Modules\Calls\Actions\Room\StartCall;
use App\Modules\Calls\Actions\Room\TellTried;
use App\Modules\Calls\Enums\CallRole;
use App\Modules\Calls\Enums\TriedReason;
use App\Modules\Calls\Models\CallDrop;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Support\MayEnter;
use App\Modules\Doctors\Support\SlotDesk;
use App\Modules\Payments\Contracts\RefundDoor;
use Illuminate\Support\Facades\DB;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\CallScene;
use Tests\Support\MyBookingFixtures;
use Tests\Support\RacePair;

/*
 * The races of a call (plan-WP-16, C1 to C4, C6, C9 to C13) with the REAL Actions on two connections that commit, at READ COMMITTED and at
 * REPEATABLE READ. The first one has written and holds its locks; the second one waits, and must see what the first one left.
 */

beforeEach(function (): void {
    $this->pair = new RacePair;
    $this->scene = CallScene::inARace($this->pair);
    $this->state = fn (): array => $this->pair->on(fn (): array => $this->scene->state());
});

afterEach(function (): void {
    CallScene::afterTheRace($this->pair);
    $this->pair->down();
});

/** One look at the open room, as the job does it. */
function call16_race_look(CallScene $scene): void
{
    app()->forgetScopedInstances();
    app(KeepTheLook::class)->handle('main');
    app(LookAtRoom::class)->handle($scene->session()->id);
}

/** So many seconds with a look every 15. */
function call16_race_run(CallScene $scene, int $seconds): void
{
    for ($left = $seconds; $left > 0; $left -= 15) {
        $scene->clock->advance(min(15, $left).' seconds');
        call16_race_look($scene);
    }
}

/** Both are in and were seen; $started: the doctor has pressed "Start" and the gate is open. */
function call16_race_both(CallScene $scene, bool $started = true): void
{
    $scene->clock->set(CalendarFixtures::at(CallScene::AT));
    $scene->enter($scene->doctorLogin);
    $scene->enter($scene->patient);
    call16_race_run($scene, 15);
    if ($started) {
        $scene->clock->advance('1 second');
        app(StartCall::class)->handle($scene->doctorLogin, $scene->consultId);
        call16_race_run($scene, 15);
    }
}

function call16_race_token(CallScene $scene, User $user, bool $takeOver = false): string
{
    app()->forgetScopedInstances();

    return app(AskToken::class)->handle($user, $scene->consultId, $takeOver)->session;
}

it('C1: both sides ask for the first place at once, and there is one try and one room', function (string $level): void {
    $scene = $this->scene;
    $answer = $this->pair->raceThenAgain($level,
        fn (): string => call16_race_token($scene, $scene->doctorLogin),
        fn (): string => call16_race_token($scene, $scene->patient),
    );

    [$sessions, $places] = $this->pair->on(fn (): array => [CallSession::query()->pluck('id')->all(), CallParticipant::query()->count()]);
    expect($answer)->toBe(['waited' => true, 'value' => $sessions[0], 'error' => null])
        ->and($sessions)->toHaveCount(1)->and($places)->toBe(2);
})->with(RacePair::LEVELS);

it('C2: the look and a notice see the same loss, and it is one loss', function (string $level): void {
    $scene = $this->scene;
    $this->pair->committed(function () use ($scene): void {
        call16_race_both($scene);
        $scene->drop($scene->patient);
        call16_race_run($scene, 15);
        $scene->clock->advance('15 seconds');
    });
    $look = function () use ($scene): bool {
        app()->forgetScopedInstances();

        return app(LookAtRoom::class)->handle($scene->session()->id);
    };
    $answer = $this->pair->raceThenAgain($level, $look, $look);

    [$drops, $place] = $this->pair->on(fn (): array => [CallDrop::query()->count(), $scene->place($scene->patient)]);
    expect($answer['error'])->toBeNull()->and($answer['waited'])->toBeTrue()
        ->and($drops)->toBe(1)->and($place->connected)->toBeFalse()->and($place->drop_count)->toBe(0);
})->with(RacePair::LEVELS);

it('C3: the doctor ends while the patient comes back, and the patient gets no new place', function (string $level): void {
    $scene = $this->scene;
    $this->pair->committed(fn () => call16_race_both($scene));
    $answer = $this->pair->raceThenAgain($level,
        fn () => app(EndCall::class)->byDoctor($scene->consultId, $scene->doctorLogin),
        fn (): string => call16_race_token($scene, $scene->patient),
    );

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'call_paused'])
        ->and($this->pair->on(fn (): int => CallSession::query()->whereNull('ended_at')->count()))->toBe(0)
        ->and(($this->state)()[0])->toBe('interrupted');
})->with(RacePair::LEVELS);

it('C3: the patient comes back first, and "End" still ends it for both', function (string $level): void {
    $scene = $this->scene;
    $this->pair->committed(fn () => call16_race_both($scene));
    $answer = $this->pair->raceThenAgain($level,
        fn (): string => call16_race_token($scene, $scene->patient),
        fn () => app(EndCall::class)->byDoctor($scene->consultId, $scene->doctorLogin),
    );

    [$open, $there] = $this->pair->on(fn (): array => [CallSession::query()->whereNull('ended_at')->count(), CallParticipant::query()->where('connected', true)->count()]);
    expect($answer['waited'])->toBeTrue()->and($answer['error'])->toBeNull()->and([$open, $there])->toBe([0, 0]);
})->with(RacePair::LEVELS);

it('C4: a caregiver whose link ends while they come in is taken out at the next look', function (string $level): void {
    // Roles are not what is raced, and this database holds none that are committed: the key of whoever acts for somebody is given here.
    app()->bind(PermissionLookup::class, fn (): PermissionLookup => new class implements PermissionLookup
    {
        public function permissionsFor(User $user): array
        {
            return [AccountPermissions::ACTING_FOR];
        }
    });
    $scene = $this->scene;
    $helper = $this->pair->committed(function () use ($scene): User {
        call16_race_both($scene, started: false);

        return BookingFixtures::caregiver($scene->person, ['consults']);
    });
    app()->forgetScopedInstances();
    expect($this->pair->committed(fn () => app(MayEnter::class)->role($helper, $scene->consultRow())))->toBe(CallRole::Caregiver);
    $answer = $this->pair->race($level,
        function () use ($helper): void {
            DB::table('access_grants')->where('grantee_id', $helper->id)->update(['revoked_at' => now()]);
            DB::table('caregiver_links')->where('caregiver_user_id', $helper->id)->update(['status' => 'revoked', 'revoked_at' => now()]);
        },
        fn (): string => call16_race_token($scene, $helper),
    );
    // Nobody waits for anybody here: they came in on a right that still stood, so the next look has to find them.
    expect([$answer['waited'], $answer['error']])->toBe([false, null])->and($answer['value'])->toBeString();

    $this->pair->committed(function () use ($scene, $helper): void {
        $scene->server->join($scene->session()->livekit_room, $scene->place($helper)->livekit_identity);
        call16_race_run($scene, 15);
        expect($scene->place($helper)->removed_reason)->toBe('right_lost')
            ->and($scene->server->askedFor('remove'))->toBe([$scene->place($helper)->livekit_identity]);
        app()->forgetScopedInstances();
        expect(RacePair::outcome(fn () => app(AskToken::class)->handle($helper, $scene->consultId))['error'])->toContain('NotFoundHttpException');
    });
})->with(RacePair::LEVELS);

it('C6: a booking that is cancelled while the gate opens has no call', function (string $level): void {
    $scene = $this->scene;
    [$staff, $version] = $this->pair->committed(function () use ($scene): array {
        call16_race_both($scene, started: false);
        CallSession::query()->update(['started_at' => $scene->clock->now()]);

        return [User::factory()->kind('staff')->create(), MyBookingFixtures::version($scene->bookingId)];
    });
    $answer = $this->pair->raceThenAgain($level,
        fn () => app(CancelBooking::class)->handle($scene->bookingId, CancelBy::office($staff, true, null, 'asked by phone', $version)),
        fn (): bool => app(OpenGate::class)->handle($scene->consultId),
    );

    expect($answer)->toBe(['waited' => true, 'value' => false, 'error' => null])
        ->and(($this->state)())->toBe(['cancelled', null, 'cancelled', null])
        ->and($this->pair->on(fn () => $scene->session()->gate_opened_at))->toBeNull();
})->with(RacePair::LEVELS);

it('C6: the gate that opened first keeps the booking', function (string $level): void {
    $scene = $this->scene;
    [$staff, $version] = $this->pair->committed(function () use ($scene): array {
        call16_race_both($scene, started: false);
        CallSession::query()->update(['started_at' => $scene->clock->now()]);

        return [User::factory()->kind('staff')->create(), MyBookingFixtures::version($scene->bookingId)];
    });
    $answer = $this->pair->raceThenAgain($level,
        fn (): bool => app(OpenGate::class)->handle($scene->consultId),
        fn (): string => app(CancelBooking::class)->handle($scene->bookingId, CancelBy::office($staff, true, null, 'asked by phone', $version))->status,
    );

    expect($answer['waited'])->toBeTrue()->and($answer['value'])->toBeNull()->and($answer['error'])->not->toBeNull()
        ->and(array_slice(($this->state)(), 0, 3))->toBe(['in_progress', null, 'in_call']);
})->with(RacePair::LEVELS);

/** The patient is gone for good and the clock of the question has run out this second. */
function call16_race_overdue(CallScene $scene): void
{
    call16_race_both($scene);
    $scene->drop($scene->patient);
    call16_race_run($scene, 45);
    $scene->clock->set($scene->session()->decide_until);
    app(KeepTheLook::class)->handle('main');
    CallSession::query()->whereKey($scene->session()->id)->update(['decide_until' => $scene->clock->now()]);
}

it('C9: the clock and the answer of the doctor at one moment are one answer', function (string $level, bool $clockFirst): void {
    $scene = $this->scene;
    $this->pair->committed(fn () => call16_race_overdue($scene));
    $clock = fn () => app(DecideOverdue::class)->handle();
    $doctor = fn (): bool => app(AnswerEnough::class)->byDoctor($scene->doctorLogin, $scene->consultId, true, null);

    $answer = $this->pair->raceThenAgain($level, $clockFirst ? $clock : $doctor, $clockFirst ? $doctor : $clock);

    [$session, $decided] = $this->pair->on(fn (): array => [$scene->session(), DB::table('audit_logs')->where('action', 'call.decided')->where('subject_id', $scene->session()->id)->count()]);
    expect($answer['waited'])->toBeTrue()->and($answer['error'])->toBeNull()->and($decided)->toBe(1)
        ->and(($this->state)())->toBe($clockFirst ? ['ended', null, 'completed', 'to_office'] : ['ended', 'enough', 'completed', 'enough'])
        ->and($session->doctor_statement)->toBe($clockFirst ? 'enough' : null);
})->with(RacePair::LEVELS)->with(['the clock first' => true, 'the doctor first' => false]);

it('C9: the patient is back while the clock runs out, and the call goes on', function (string $level): void {
    $scene = $this->scene;
    $this->pair->committed(function () use ($scene): void {
        call16_race_overdue($scene);
        $scene->enter($scene->patient);
        $scene->clock->advance('1 second');
    });
    $answer = $this->pair->raceThenAgain($level,
        fn (): bool => app(LookAtRoom::class)->handle($scene->session()->id),
        fn () => app(DecideOverdue::class)->handle(),
    );

    expect($answer['waited'])->toBeTrue()->and($answer['error'])->toBeNull()
        ->and(($this->state)())->toBe(['in_progress', null, 'in_call', null])
        ->and($this->pair->on(fn () => $scene->session()->decide_until))->toBeNull();
})->with(RacePair::LEVELS);

it('C10: one person on two devices at once has one place', function (string $level): void {
    $scene = $this->scene;
    $answer = $this->pair->raceThenAgain($level,
        fn (): string => call16_race_token($scene, $scene->patient),
        fn (): string => call16_race_token($scene, $scene->patient, takeOver: true),
    );

    expect($answer['waited'])->toBeTrue()->and($answer['error'])->toBeNull()
        ->and($this->pair->on(fn (): int => CallParticipant::query()->where('user_id', $scene->patient->id)->count()))->toBe(1);
})->with(RacePair::LEVELS);

it('C11: a call-back at the moment its clock runs out runs or is over, never both', function (string $level, bool $clockFirst): void {
    $scene = $this->scene;
    $this->pair->committed(function () use ($scene): void {
        call16_race_overdue($scene);
        $scene->clock->set($scene->clock->now()->subSecond());
        app(CallAgain::class)->handle($scene->doctorLogin, $scene->consultId);
        $scene->enter($scene->doctorLogin);
        $scene->enter($scene->patient);
        // Seen, and the gate still shut.
        CallParticipant::query()->where('call_session_id', $scene->session()->id)->update(['connected' => true, 'seen_at' => $scene->clock->now(), 'joined_at' => $scene->clock->now()]);
        $scene->clock->advance('2 seconds');
        app(KeepTheLook::class)->handle('main');
        CallSession::query()->whereKey($scene->session()->id)->update(['decide_until' => $scene->clock->now()]);
    });
    $clock = fn () => app(DecideOverdue::class)->handle();
    $gate = fn (): bool => app(OpenGate::class)->handle($scene->consultId);

    $answer = $this->pair->raceThenAgain($level, $clockFirst ? $clock : $gate, $clockFirst ? $gate : $clock);

    [$session, $consult] = $this->pair->on(fn (): array => [$scene->session(), $scene->consultRow()]);
    expect($answer['waited'])->toBeTrue()->and($answer['error'])->toBeNull()
        ->and($consult->status)->toBe($clockFirst ? 'ended' : 'in_progress')
        ->and($session->ended_at === null)->toBe(! $clockFirst)
        ->and($session->gate_opened_at === null)->toBe($clockFirst);
})->with(RacePair::LEVELS)->with(['the clock first' => true, 'the gate first' => false]);

/** The clock has run out and the consult waits for the office. */
function call16_race_with_office(CallScene $scene): User
{
    call16_race_overdue($scene);
    app(DecideOverdue::class)->handle();
    expect($scene->state())->toBe(['ended', null, 'completed', 'to_office']);

    return User::factory()->kind('staff')->create();
}

/**
 * The office closes the consult for a doctor who never did (plan-WP-17, CloseForDoctor): person, booking, consult, then the part of the
 * money through the same door. It is written here by hand until both stand in one tree.
 */
function call16_race_close_for_doctor(CallScene $scene): bool
{
    return DB::transaction(function () use ($scene): bool {
        $row = $scene->consultRow();
        foreach (['persons' => $row->person_id, 'bookings' => $row->booking_id, 'consults' => $row->id] as $table => $id) {
            DB::update("UPDATE {$table} SET updated_at = updated_at WHERE id = ?", [$id]);
        }
        DB::table('consults')->where('id', $row->id)->update(['status' => 'closed', 'closed_at' => now(), 'checklist_done_at' => now(), 'close_kind' => 'unable_to_complete']);

        return app(RefundDoor::class)->owe($row->booking_id, 5000, 'call_not_enough');
    });
}

it('C12: two of the office answer at once, and one answer and one debt stand', function (string $level, bool $enoughFirst): void {
    $scene = $this->scene;
    $office = $this->pair->committed(fn (): User => call16_race_with_office($scene));
    $say = fn (bool $isEnough): Closure => fn () => app(AnswerEnough::class)->byOffice($office, $scene->consultId, $isEnough, 'We spoke with both.');

    $answer = $this->pair->raceThenAgain($level, $say($enoughFirst), $say(! $enoughFirst));

    expect($answer['waited'])->toBeTrue()->and($answer['error'])->toBe('already_decided')
        ->and(($this->state)()[1])->toBe($enoughFirst ? 'enough' : 'not_enough')
        ->and($this->pair->on(fn (): int => DB::table('audit_logs')->where('action', 'booking.refund_owed')->where('subject_id', $scene->bookingId)->count()))->toBe($enoughFirst ? 0 : 1);
})->with(RacePair::LEVELS)->with(['enough first' => true, 'not enough first' => false]);

it('C12: the office answers while the consult is closed for the doctor, and the part is owed once', function (string $level, bool $answerFirst): void {
    $scene = $this->scene;
    $office = $this->pair->committed(fn (): User => call16_race_with_office($scene));
    $say = fn () => app(AnswerEnough::class)->byOffice($office, $scene->consultId, false, 'The patient heard nothing.');
    $close = fn (): bool => call16_race_close_for_doctor($scene);

    $answer = $this->pair->raceThenAgain($level, $answerFirst ? $say : $close, $answerFirst ? $close : $say);

    [$owed, $debt] = $this->pair->on(fn (): array => [
        DB::table('audit_logs')->where('action', 'booking.refund_owed')->where('subject_id', $scene->bookingId)->count(), MyBookingFixtures::debt($scene->bookingId),
    ]);
    expect($answer['waited'])->toBeTrue()->and($answer['error'])->toBeNull()->and($owed)->toBe(1)
        ->and(array_slice($debt, 0, 2))->toBe([$answerFirst ? 10000 : 5000, 'call_not_enough'])
        ->and(($this->state)())->toBe(['closed', 'not_enough', 'completed', 'not_enough']);
})->with(RacePair::LEVELS)->with(['the answer first' => true, 'the closing first' => false]);

/** The patient has waited past the grace of the doctor, and the doctor was never there. */
function call16_race_doctor_missing(CallScene $scene): void
{
    $scene->clock->set(CalendarFixtures::at(CallScene::AT));
    $scene->enter($scene->patient);
    call16_race_run($scene, 330);
    expect(app(CallPresence::class)->of($scene->bookingId))->toBe(Presence::DoctorMissing);
}

/**
 * The end of a booked time nobody came to (plan-WP-12, CheckNoShows::end): slot, booking, who was there, then the end. It is written here
 * by hand until both stand in one tree.
 */
function call16_race_no_show(CallScene $scene): bool
{
    return DB::transaction(function () use ($scene): bool {
        app(SlotDesk::class)->lock((string) $scene->bookingRow()->slot_id);
        $booking = Booking::query()->whereKey($scene->bookingId)->lockForUpdate()->firstOrFail();
        if ($booking->status !== BookingStatus::Confirmed->value || app(CallPresence::class)->of($booking->id) !== Presence::DoctorMissing) {
            return false;
        }
        $booking->transitionTo(BookingStatus::NoShowDoctor, 'doctor_no_show');
        app(MoveConsult::class)->handle($booking->id, 'cancelled');

        return true;
    });
}

it('C13: the doctor is seen in the second in which the no-show is decided, and only one of the two stands', function (string $level, bool $seenFirst): void {
    $scene = $this->scene;
    $this->pair->committed(function () use ($scene): void {
        call16_race_doctor_missing($scene);
        $scene->enter($scene->doctorLogin);
        // Asked for a place and not seen yet would be "unknown" by itself; here the place is an old one, so only the look decides.
        CallParticipant::query()->where('user_id', $scene->doctorLogin->id)->update(['token_at' => $scene->clock->now()->subHour()]);
        $scene->clock->advance('5 seconds');
    });
    $look = fn (): bool => app(LookAtRoom::class)->handle($scene->session()->id);
    $end = fn (): bool => call16_race_no_show($scene);

    $answer = $this->pair->raceThenAgain($level, $seenFirst ? $look : $end, $seenFirst ? $end : $look);

    // That they came a second too late is written down all the same: a person may overrule the no-show.
    expect($answer)->toBe(['waited' => true, 'value' => ! $seenFirst, 'error' => null])
        ->and(array_slice(($this->state)(), 0, 3))->toBe($seenFirst ? ['waiting', null, 'confirmed'] : ['cancelled', null, 'no_show_doctor'])
        ->and($this->pair->on(fn (): bool => $scene->place($scene->doctorLogin)->seen_at !== null))->toBeTrue();

    // And now the doctor presses "Start".
    $start = $this->pair->committed(function () use ($scene): array {
        app()->forgetScopedInstances();
        $scene->clock->advance('1 second');

        return RacePair::outcome(function () use ($scene): bool {
            app(StartCall::class)->handle($scene->doctorLogin, $scene->consultId);
            app(OpenGate::class)->handle($scene->consultId);

            return $scene->session()->gate_opened_at !== null;
        });
    });
    expect($start)->toBe($seenFirst ? ['value' => true, 'error' => null] : ['value' => null, 'error' => 'call_over'])
        ->and(array_slice(($this->state)(), 0, 3))->toBe($seenFirst ? ['in_progress', null, 'in_call'] : ['cancelled', null, 'no_show_doctor']);
})->with(RacePair::LEVELS)->with(['the look first' => true, 'the no-show first' => false]);

it('C13: whoever asks for a place, or says that they cannot come in, in that second is no no-show either', function (string $level, string $how, bool $doctorFirst): void {
    $scene = $this->scene;
    $this->pair->committed(fn () => call16_race_doctor_missing($scene));
    $doctor = $how === 'place' ? fn (): string => call16_race_token($scene, $scene->doctorLogin)
        : fn () => app(TellTried::class)->handle($scene->doctorLogin, $scene->consultId, TriedReason::NoMicrophone);
    $end = fn (): bool => call16_race_no_show($scene);

    $answer = $this->pair->raceThenAgain($level, $doctorFirst ? $doctor : $end, $doctorFirst ? $end : $doctor);

    expect($answer['waited'])->toBeTrue()->and($answer['error'])->toBe($doctorFirst ? null : 'call_over')
        ->and($this->pair->on(fn (): int => CallParticipant::query()->where('user_id', $scene->doctorLogin->id)->count()))->toBe($doctorFirst ? 1 : 0)
        ->and(array_slice(($this->state)(), 0, 3))->toBe($doctorFirst ? ['waiting', null, 'confirmed'] : ['cancelled', null, 'no_show_doctor']);
})->with(RacePair::LEVELS)->with(['a place' => 'place', 'cannot come in' => 'tried'])->with(['the doctor first' => true, 'the no-show first' => false]);
