<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Booking\Actions\NoShow\CheckNoShows;
use App\Modules\Booking\Actions\Queue\TakePatientBack;
use App\Modules\Booking\Contracts\CallPresence;
use App\Modules\Booking\Contracts\Presence;
use App\Modules\Booking\Jobs\TickInstantQueueJob;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\PatientLine;
use App\Modules\Calls\Actions\Chat\WriteMessage;
use App\Modules\Calls\Actions\GiveConsultDoctor;
use App\Modules\Calls\Actions\Room\AnswerEnough;
use App\Modules\Calls\Actions\Room\AskToken;
use App\Modules\Calls\Actions\Room\CallAgain;
use App\Modules\Calls\Actions\Room\EndCall;
use App\Modules\Calls\Actions\Room\StartCall;
use App\Modules\Calls\Actions\Room\TellTried;
use App\Modules\Calls\Actions\Room\TickPoint;
use App\Modules\Calls\Enums\CallRole;
use App\Modules\Calls\Enums\TriedReason;
use App\Modules\Calls\Http\Support\CallState;
use App\Modules\Calls\Models\CallMessage;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Models\CallRing;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\ConsultChecklistItem;
use App\Modules\Calls\Support\CallProblem;
use App\Modules\Calls\Support\ConsultRows;
use App\Modules\Calls\Support\RingPatient;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\BookingFixtures;
use Tests\Support\CallScene;
use Tests\Support\DutyFixtures as Duty;
use Tests\Support\DutyPagesContract;
use Tests\Support\MessageFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\QueueFixtures as Q;
use Tests\Support\RosterFixtures;

uses(RefreshDatabase::class);

/*
 * The call of "a doctor now" (plan-WP-12b with plan-WP-16): a booking without a slot, whose start is the yes of the doctor and whose
 * doctor holds a seat on the shift. Every end of the call ends the place in the line and frees that seat.
 */

beforeEach(function (): void {
    $this->withoutVite();
    // The looks at the room run as in life; the look at the line is called by hand.
    Queue::fake([TickInstantQueueJob::class]);
});

function call16_line(CallScene $scene): Booking
{
    return Booking::query()->findOrFail($scene->bookingId);
}

/** @return list<mixed> booking, entry, refund, consult, seat of the doctor */
function call16_line_state(CallScene $scene): array
{
    return [...Q::state(call16_line($scene)), Q::seat($scene->shift, $scene->doctor)];
}

function call16_line_check(): void
{
    app()->forgetScopedInstances();
    app(CheckNoShows::class)->handle();
}

function call16_line_there(CallScene $scene): Presence
{
    app()->forgetScopedInstances();

    return app(CallPresence::class)->of($scene->bookingId);
}

/** @return array<string, mixed> the waiting page of the patient */
function call16_line_page(CallScene $scene): array
{
    OfficeFixtures::signIn($scene->patient, Surface::PatientWeb);

    $page = json_decode((string) json_encode(OfficeFixtures::visit("/app/people/{$scene->person->id}/bookings/{$scene->bookingId}/queue")->assertOk()->viewData('page')), true);

    return DutyPagesContract::own('InstantWaitPage', $page['props']);
}

/** @return array<string, mixed>|null the patient on the duty desk */
function call16_line_desk(CallScene $scene): ?array
{
    return Duty::page($scene->doctorLogin, Duty::DESK, 'DutyDeskPage')['patient'];
}

/** The supervisor puts the patient back into the line, while another doctor is there. @return array{0: Doctor, 1: User} */
function call16_line_next(CallScene $scene): array
{
    $next = RosterFixtures::doctor(['DUT'], 'Karim Uddin');
    DB::table('duty_shift_members')->insert([
        'duty_shift_id' => $scene->shift->id, 'doctor_id' => $next->id, 'role' => 'duty_doctor', 'availability' => 'available', 'created_at' => now(), 'updated_at' => now(),
    ]);
    app(TakePatientBack::class)->intoTheLine(Duty::leader($scene->shift), Q::entry(call16_line($scene))->id, Duty::REASON);

    return [$next, RosterFixtures::login($next)];
}

it('locks person, seat, booking, entry and consult for a booking without a slot, and no seat before a doctor said yes', function (): void {
    $order = function (string $consultId): array {
        $seen = [];
        DB::listen(function ($query) use (&$seen): void {
            if (preg_match('/^(?:update "?(\w+)"? set "?updated_at"? = "?updated_at"?|select .* from "(\w+)" .* for (?:no key )?update)/is', $query->sql, $found) === 1) {
                $seen[] = $found[1] !== '' ? $found[1] : $found[2];
            }
        });
        DB::transaction(fn () => app(ConsultRows::class)->lockWithBooking($consultId));
        Event::forget(QueryExecuted::class);

        return array_values(array_unique($seen));
    };

    expect($order(CallScene::fromTheLine()->consultId))->toBe(['persons', 'duty_shift_members', 'bookings', 'queue_entries', 'consults'])
        ->and($order(CallScene::fromTheLine(taken: false)->consultId))->toBe(['persons', 'bookings', 'queue_entries', 'consults']);
});

it('leads the patient from the waiting page and the doctor from the desk into the call, once a doctor said yes', function (): void {
    $scene = CallScene::fromTheLine(taken: false);
    expect(call16_line_page($scene))->state->toBe('waiting')->callUrl->toBeNull()
        ->and(fn () => $scene->enter($scene->patient))->toThrow(CallProblem::class, 'no_doctor_yet');

    Q::taken(call16_line($scene), $scene->doctor);
    $patient = "/app/people/{$scene->person->id}/consults/{$scene->consultId}/call";
    expect(call16_line_page($scene))->state->toBe('assigned')->callUrl->toBe($patient)
        // The practice button would end what the call has to end.
        ->and(call16_line_desk($scene))->callUrl->toBe("/console/consults/{$scene->consultId}/work")->finishUrl->toBeNull();

    $scene->talking(30);
    expect(call16_line_page($scene))->state->toBe('assigned')->callUrl->toBe($patient)->leave->toBeNull()
        ->and(call16_line_desk($scene)['callUrl'])->toBe("/console/consults/{$scene->consultId}/work");
});

it('leads a caregiver from the waiting page into the call only with the right to join calls', function (array $scopes, bool $may): void {
    $scene = CallScene::fromTheLine();
    $url = "/app/people/{$scene->person->id}/bookings/{$scene->bookingId}/queue";
    PeopleFixtures::web(BookingFixtures::caregiver($scene->person, $scopes));
    $page = PeopleFixtures::page($url)[1];

    expect($page)->state->toBe('assigned')
        ->callUrl->toBe($may ? "/app/people/{$scene->person->id}/consults/{$scene->consultId}/call" : null)
        ->callClosed->toBe($may ? null : __('booking_errors.call_not_yours'));
})->with(['with it' => [['bookings', 'consults'], true], 'without it' => [['bookings'], false]]);

it('keeps the practice button where calls are switched off', function (): void {
    $scene = CallScene::fromTheLine();
    MessageFixtures::setting('calls.enabled', false);

    expect(call16_line_page($scene)['callUrl'])->toBeNull()
        ->and(call16_line_desk($scene))->callUrl->toBeNull()->finishUrl->toBe('/console/duty/patients/'.Q::entry(call16_line($scene))->id.'/finish');
});

it('runs from the start to the end: the seat is free, the place in the line is done, nothing is owed', function (): void {
    $scene = CallScene::fromTheLine();
    expect($scene->talking(310)->session()->gate_opened_at)->not->toBeNull()
        ->and(call16_line_state($scene))->toBe(['in_call', 'assigned', null, 'in_progress', 'busy']);

    // The shift is over and the runner looks, and the no-show rule too: a patient who talks is nobody's to move.
    $scene->clock->advance('10 seconds');
    Q::tick();
    call16_line_check();
    expect(call16_line_state($scene))->toBe(['in_call', 'assigned', null, 'in_progress', 'busy']);

    app(EndCall::class)->byDoctor($scene->consultId, $scene->doctorLogin);
    expect(call16_line_state($scene))->toBe(['completed', 'done', null, 'ended', 'available'])
        ->and($scene->consultRow()->service_outcome)->toBe('enough')
        ->and(Q::entry(call16_line($scene))->ended_at)->not->toBeNull()
        ->and(DB::table('booking_status_history')->where('booking_id', $scene->bookingId)->where('to_status', 'completed')->count())->toBe(1)
        ->and(call16_line_page($scene))->state->toBe('ended')->callUrl->toBeNull();
});

it('gives the part back after "not enough", and the doctor may take the next patient', function (): void {
    $scene = CallScene::fromTheLine();
    MyBookingFixtures::basket(call16_line($scene));
    $scene->talking(60);
    app(EndCall::class)->byDoctor($scene->consultId, $scene->doctorLogin);
    expect(call16_line_state($scene))->toBe(['in_call', 'assigned', null, 'interrupted', 'busy']);

    app()->forgetScopedInstances();
    app(AnswerEnough::class)->byDoctor($scene->doctorLogin, $scene->consultId, false, 'The patient heard nothing.');
    expect(call16_line_state($scene))->toBe(['completed', 'done', 'call_not_enough 10000', 'ended', 'available'])
        ->and($scene->consultRow()->service_outcome)->toBe('not_enough')
        ->and(array_slice(MyBookingFixtures::debt($scene->bookingId), 0, 2))->toBe([10000, 'call_not_enough']);
});

it('lets the office decide when the doctor was lost, and does not keep the seat for it', function (): void {
    $scene = CallScene::fromTheLine()->talking(400);
    $scene->drop($scene->doctorLogin);
    $scene->run(16 * 60);

    expect($scene->state()[3])->toBe('to_office')->and(call16_line_state($scene))->toBe(['completed', 'done', null, 'ended', 'available']);
});

it('calls it off with everything back when both were there and went, and the place in the line ends with it', function (): void {
    $scene = CallScene::fromTheLine();
    MyBookingFixtures::basket(call16_line($scene));
    $scene->enter($scene->doctorLogin);
    $scene->enter($scene->patient);
    $scene->run(60);
    $scene->drop($scene->doctorLogin);
    $scene->drop($scene->patient);
    $scene->run(960);

    expect(call16_line_state($scene))->toBe(['cancelled', 'left', 'call_not_started 10000', 'cancelled', 'available'])
        ->and($scene->state()[3])->toBe('cancelled')
        ->and(array_slice(MyBookingFixtures::debt($scene->bookingId), 0, 2))->toBe([10000, 'call_not_started'])
        ->and(Q::told('booking.queue_ended'))->toBe(1)
        ->and(DB::table('audit_logs')->where('action', 'booking.cancelled')->where('subject_id', $scene->bookingId)->count())->toBe(1);
});

it('reads the real attendance: a doctor who does not come loses the patient to the line, a patient who does not come is a no-show', function (string $who, Presence $answer, array $state): void {
    $scene = CallScene::fromTheLine();
    $scene->enter($who === 'patient' ? $scene->patient : $scene->doctorLogin);
    // The grace of the doctor is 5 minutes, that of the patient 10.
    $scene->run(4 * 60);
    call16_line_check();
    expect(call16_line_state($scene)[0])->toBe('assigned');
    $scene->run(6 * 60 + 15);
    expect(call16_line_there($scene))->toBe($answer);
    call16_line_check();

    expect(call16_line_state($scene))->toBe($state);
})->with([
    'only the patient came' => ['patient', Presence::DoctorMissing, ['in_queue', 'waiting', null, 'waiting', 'away']],
    'only the doctor came' => ['doctor', Presence::PatientMissing, ['no_show_patient', 'left', 'patient_no_show 0', 'cancelled', 'available']],
]);

it('judges nobody when our side could be the reason: people are called instead', function (): void {
    $scene = CallScene::fromTheLine();
    $scene->enter($scene->patient);
    // Nobody looked for six minutes.
    $scene->clock->advance('6 minutes');
    call16_line_check();

    expect(call16_line_state($scene))->toBe(['assigned', 'assigned', null, 'waiting', 'busy'])->and(Q::entry(call16_line($scene))->attention_at)->not->toBeNull();
});

it('takes the first doctor out when the patient goes to the next one, and the next one starts anew', function (): void {
    $scene = CallScene::fromTheLine();
    $scene->enter($scene->doctorLogin);
    $scene->run(15);
    $scene->start();
    expect($scene->session()->started_at)->not->toBeNull();
    [$next, $login] = call16_line_next($scene);

    $state = fn (): array => app(CallState::class)->of($scene->consultRow(), $scene->patient->id, CallRole::Patient);
    expect($scene->place($scene->doctorLogin))->connected->toBeFalse()->removed_reason->toBe('other_doctor')
        ->and($scene->session()->started_at)->toBeNull()
        ->and($state())->doctorId->toBeNull()->waitsFor->toBe('doctor')
        ->and(call16_line_page($scene))->state->toBe('waiting')->callUrl->toBeNull()
        ->and(fn () => app(AskToken::class)->handle($scene->doctorLogin, $scene->consultId))->toThrow(NotFoundHttpException::class);

    $scene->clock->advance('5 seconds');
    Q::tick();
    Q::taken(call16_line($scene), $next);
    $scene->enter($scene->patient);
    expect($state()['doctorId'])->toBe($next->id);
    // The call server still names the first doctor when the next look comes: they are put out and count for nobody.
    $scene->run(15);
    expect($scene->session()->gate_opened_at)->toBeNull()->and($scene->server->look($scene->session()->livekit_room)?->find($scene->place($scene->doctorLogin)->livekit_identity))->toBeNull();

    $scene->run(5 * 60);
    expect(call16_line_there($scene))->toBe(Presence::DoctorMissing);

    // The next doctor comes after all: the call begins with their own "Start" and not with the old one.
    $scene->enter($login);
    $scene->run(15);
    expect($scene->session()->gate_opened_at)->toBeNull();
    app()->forgetScopedInstances();
    app(StartCall::class)->handle($login, $scene->consultId);
    $scene->run(15);
    expect($scene->session()->gate_opened_at)->not->toBeNull()->and($scene->bookingRow()->status)->toBe('in_call');
});

/** What this doctor could have left behind: start, end, places, points, bells, lines, answers of the open try. @return list<mixed> */
function call16_line_traces(CallScene $scene): array
{
    $session = $scene->session();

    return [
        $session->started_at?->toIso8601String(), $session->ended_at?->toIso8601String(), CallSession::query()->where('consult_id', $scene->consultId)->count(),
        CallParticipant::query()->where('role', 'doctor')->whereNull('removed_at')->count(), CallParticipant::query()->whereNotNull('tried_at')->count(),
        ConsultChecklistItem::query()->count(), CallRing::query()->count(), CallMessage::query()->count(), $scene->consultRow()->service_outcome,
    ];
}

/**
 * Does $change once, in the moment in which the next transaction of the call begins: the quick question was asked, the lock is not taken
 * yet. It stands inside that transaction, so a press that is refused takes it back too; two connections are in Wp16LineRaceTest.
 */
function call16_line_between(Closure $change): void
{
    $isDone = false;
    Event::listen(TransactionBeginning::class, function () use (&$isDone, $change): void {
        if (! $isDone) {
            $isDone = true;
            $change();
        }
    });
}

it('asks again behind the lock: a doctor whose patient was taken back in that second does nothing any more', function (Closure $press): void {
    $scene = CallScene::fromTheLine();
    $scene->enter($scene->patient);
    $scene->run(15);
    $traces = call16_line_traces($scene);
    $isBack = false;
    app()->forgetScopedInstances();
    call16_line_between(function () use ($scene, &$isBack): void {
        $isBack = app(PatientLine::class)->backInLine($scene->bookingId, 'supervisor', 30);
    });

    expect(fn () => $press($scene))->toThrow(NotFoundHttpException::class)
        ->and($isBack)->toBeTrue()->and(call16_line_traces($scene))->toBe($traces);
})->with([
    '"Start"' => [fn (CallScene $scene) => app(StartCall::class)->handle($scene->doctorLogin, $scene->consultId)],
    'a place' => [fn (CallScene $scene) => app(AskToken::class)->handle($scene->doctorLogin, $scene->consultId)],
    '"End"' => [fn (CallScene $scene) => app(EndCall::class)->byDoctor($scene->consultId, $scene->doctorLogin)],
    'a point' => [fn (CallScene $scene) => app(TickPoint::class)->handle($scene->doctorLogin, $scene->consultId, 'said_name_degree', 'done')],
    'the bell' => [fn (CallScene $scene) => app(RingPatient::class)->ifMissing($scene->consultId, $scene->doctorLogin)],
    '"I could not get in"' => [fn (CallScene $scene) => app(TellTried::class)->handle($scene->doctorLogin, $scene->consultId, TriedReason::NoMicrophone)],
    'a message' => [fn (CallScene $scene) => app(WriteMessage::class)->handle($scene->doctorLogin, $scene->consultId, 'I am coming.')],
]);

it('asks again behind the lock while a call is held: a doctor suspended in that second neither answers nor calls again', function (Closure $press): void {
    $scene = CallScene::fromTheLine()->talking(60);
    app(EndCall::class)->byDoctor($scene->consultId, $scene->doctorLogin);
    app()->forgetScopedInstances();
    call16_line_between(function () use ($scene): void {
        DB::table('doctors')->where('id', $scene->doctor->id)->update(['status' => 'suspended', 'is_bookable' => false]);
    });

    expect(fn () => $press($scene))->toThrow(NotFoundHttpException::class)
        ->and($scene->state())->toBe(['interrupted', null, 'in_call', null])
        ->and(CallSession::query()->where('consult_id', $scene->consultId)->count())->toBe(1);
})->with([
    '"was it enough"' => [fn (CallScene $scene) => app(AnswerEnough::class)->byDoctor($scene->doctorLogin, $scene->consultId, true, null)],
    '"call again"' => [fn (CallScene $scene) => app(CallAgain::class)->handle($scene->doctorLogin, $scene->consultId)],
]);

it('takes the first doctor out also when the next one takes over directly', function (): void {
    $scene = CallScene::fromTheLine();
    $scene->enter($scene->doctorLogin);
    $scene->enter($scene->patient);
    $scene->run(15);
    $next = RosterFixtures::doctor(['DUT'], 'Karim Uddin');
    $give = fn (string $doctorId) => DB::transaction(function () use ($scene, $doctorId): void {
        // The booking first, and with it the consult already names the new doctor (its foreign key follows the booking).
        DB::table('bookings')->where('id', $scene->bookingId)->update(['doctor_id' => $doctorId]);
        app(GiveConsultDoctor::class)->handle($scene->bookingId, $doctorId, $scene->shift->id, 'first');
    });
    CallSession::query()->whereKey($scene->session()->id)->update(['started_at' => $scene->clock->now()]);

    // The same doctor once more changes nothing.
    $give($scene->doctor->id);
    expect($scene->session()->started_at)->not->toBeNull()->and($scene->place($scene->doctorLogin))->connected->toBeTrue()->removed_at->toBeNull();

    $give($next->id);
    expect($scene->session()->started_at)->toBeNull()
        ->and($scene->place($scene->doctorLogin))->connected->toBeFalse()->removed_reason->toBe('other_doctor')
        ->and($scene->place($scene->patient)->connected)->toBeTrue();
});

it('changes no doctor while the gate is open, nor while the call is held', function (bool $isHeld): void {
    $scene = CallScene::fromTheLine()->talking(60);
    if ($isHeld) {
        app(EndCall::class)->byDoctor($scene->consultId, $scene->doctorLogin);
    }
    $next = RosterFixtures::doctor(['DUT'], 'Karim Uddin');

    expect(app(PatientLine::class)->backInLine($scene->bookingId, 'supervisor', 30))->toBeFalse()
        ->and(fn () => DB::transaction(fn () => app(GiveConsultDoctor::class)->handle($scene->bookingId, null, null, 'first')))->toThrow(LogicException::class)
        ->and(fn () => DB::transaction(fn () => app(GiveConsultDoctor::class)->handle($scene->bookingId, $next->id, $scene->shift->id, 'first')))->toThrow(LogicException::class)
        // Nor past our code: the table itself refuses it.
        ->and(fn () => DB::transaction(fn () => DB::table('bookings')->where('id', $scene->bookingId)->update(['doctor_id' => $next->id])))->toThrow(QueryException::class)
        ->and($scene->consultRow()->doctor_id)->toBe($scene->doctor->id)->and($scene->session()->started_at)->not->toBeNull();
})->with(['the gate is open' => false, 'the call is held' => true]);

it('makes a token worthless that the first doctor got and has not used yet, at every look', function (): void {
    $scene = CallScene::fromTheLine();
    $scene->enter($scene->patient);
    app()->forgetScopedInstances();
    app(AskToken::class)->handle($scene->doctorLogin, $scene->consultId);
    $place = $scene->place($scene->doctorLogin)->livekit_identity;
    app(PatientLine::class)->backInLine($scene->bookingId, 'supervisor', 30);
    // Without waiting for the next look.
    expect($scene->server->askedFor('remove'))->toBe([$place]);

    // Their token could have been signed a moment later than that: so each look says it again.
    $scene->run(15);
    expect($scene->server->askedFor('remove'))->toBe([$place, $place]);
});
