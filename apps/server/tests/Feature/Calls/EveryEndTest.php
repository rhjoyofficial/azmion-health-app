<?php

declare(strict_types=1);

use App\Modules\Booking\Contracts\CallPresence;
use App\Modules\Booking\Contracts\Presence;
use App\Modules\Calls\Actions\Room\AnswerEnough;
use App\Modules\Calls\Actions\Room\CallAgain;
use App\Modules\Calls\Actions\Room\EndCall;
use App\Modules\Calls\Models\CallDrop;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Support\CallProblem;
use App\Modules\Payments\Contracts\RefundDoor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\CalendarFixtures;
use Tests\Support\CallScene;
use Tests\Support\MessageFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\OfficeFixtures;

uses(RefreshDatabase::class);

/*
 * plan-WP-16, "Every end, in one table": one case for each row that a call can bring, against the real guards of the tables. The rows of
 * the no-show itself (1 and 3) are the rule of WP-12; here stands what it is told. Row 5 (consent by voice) comes with 16b.
 */

function call16_end(CallScene $scene): void
{
    app()->forgetScopedInstances();
    app(EndCall::class)->byDoctor($scene->consultId, $scene->doctorLogin);
}

function call16_answer(CallScene $scene, bool $enough, ?string $note = null): bool
{
    app()->forgetScopedInstances();

    return app(AnswerEnough::class)->byDoctor($scene->doctorLogin, $scene->consultId, $enough, $note);
}

function call16_again(CallScene $scene): void
{
    app()->forgetScopedInstances();
    app(CallAgain::class)->handle($scene->doctorLogin, $scene->consultId);
}

/** Both have a place and are gone at the same moment, before the gate. */
function call16_both_waited(CallScene $scene): void
{
    $scene->clock->set(CalendarFixtures::at(CallScene::AT));
    $scene->enter($scene->doctorLogin);
    $scene->enter($scene->patient);
    $scene->run(60);
}

beforeEach(fn () => $this->scene = CallScene::booked());

it('row 4: calls it off with the money back when both went and nobody can say who was first', function (): void {
    MyBookingFixtures::basket($this->scene->bookingRow());
    call16_both_waited($this->scene);
    $this->scene->drop($this->scene->doctorLogin);
    $this->scene->drop($this->scene->patient);
    $this->scene->run(870);
    expect($this->scene->state())->toBe(['waiting', null, 'confirmed', null]);
    $this->scene->run(60);

    expect($this->scene->state())->toBe(['cancelled', null, 'cancelled', 'cancelled'])
        ->and(array_slice(MyBookingFixtures::debt($this->scene->bookingId), 0, 2))->toBe([10000, 'call_not_started']);
});

it('row 4: calls it off when the gate never opened in two hours', function (): void {
    call16_both_waited($this->scene);
    $this->scene->run(7000);
    expect($this->scene->state()[0])->toBe('waiting');
    $this->scene->run(240);

    expect($this->scene->state())->toBe(['cancelled', null, 'cancelled', 'cancelled']);
});

it('rows 1 to 3: moves nothing by itself, the no-show rule and the office do', function (): void {
    $this->scene->clock->set(CalendarFixtures::at(CallScene::AT));
    $this->scene->enter($this->scene->patient);
    $this->scene->run(1800);

    expect($this->scene->state())->toBe(['waiting', null, 'confirmed', null])->and(app(CallPresence::class)->of($this->scene->bookingId))->toBe(Presence::DoctorMissing);
});

it('row 6: goes on in the same room when the call server stood still before the gate', function (): void {
    call16_both_waited($this->scene);
    $this->scene->server->away();
    $this->scene->run(120);
    $this->scene->server->away(false);
    $this->scene->run(15);

    expect(CallSession::query()->count())->toBe(1)->and($this->scene->place($this->scene->patient)->connected)->toBeTrue()->and($this->scene->state()[0])->toBe('waiting');
});

it('row 7: is held when the doctor ends after five minutes together', function (): void {
    $this->scene->talking(330);
    call16_end($this->scene);

    expect($this->scene->state())->toBe(['ended', 'enough', 'completed', 'enough'])
        ->and($this->scene->consultRow()->ended_at?->equalTo($this->scene->clock->now()))->toBeTrue()
        ->and($this->scene->server->look($this->scene->session()->livekit_room))->toBeNull();
});

it('row 7: ends by itself after two hours', function (): void {
    $this->scene->talking(7215);

    expect($this->scene->state())->toBe(['ended', 'enough', 'completed', 'enough'])->and($this->scene->session()->end_reason)->toBe('time_limit');
});

it('rows 8 and 17: asks after a short call, and "yes" completes it', function (): void {
    $this->scene->talking(240);
    call16_end($this->scene);
    expect($this->scene->state())->toBe(['interrupted', null, 'in_call', null])
        ->and($this->scene->session()->decide_until?->equalTo($this->scene->clock->now()->addMinutes(15)))->toBeTrue();

    expect(call16_answer($this->scene, true))->toBeTrue()->and($this->scene->state())->toBe(['ended', 'enough', 'completed', 'enough']);
    // The same answer twice is one answer; the other one is refused.
    expect(call16_answer($this->scene, true))->toBeTrue()->and(fn () => call16_answer($this->scene, false, 'No sound.'))->toThrow(CallProblem::class, 'already_decided');
});

it('row 18: "no" gives the money back, and needs a sentence', function (): void {
    MyBookingFixtures::basket($this->scene->bookingRow());
    $this->scene->talking(60);
    call16_end($this->scene);
    expect(fn () => call16_answer($this->scene, false, '  '))->toThrow(CallProblem::class, 'note_missing');
    call16_answer($this->scene, false, 'The picture was gone, no examination.');

    expect($this->scene->state())->toBe(['ended', 'not_enough', 'completed', 'not_enough'])
        ->and(MyBookingFixtures::debt($this->scene->bookingId)[1])->toBe('call_not_enough')
        ->and($this->scene->consultRow()->service_outcome_note)->toBe('The picture was gone, no examination.');
});

it('rows 9 and 14: holds the call when the patient is gone, and goes on when they are back in the same room', function (): void {
    $this->scene->talking(60);
    $room = $this->scene->session()->livekit_room;
    $this->scene->drop($this->scene->patient);
    $this->scene->run(15);
    expect($this->scene->state()[0])->toBe('in_progress');
    $this->scene->run(15);
    expect($this->scene->state())->toBe(['interrupted', null, 'in_call', null])->and(CallDrop::query()->sole()->party)->toBe('patient');
    $this->scene->enter($this->scene->patient);
    $this->scene->run(15);

    expect($this->scene->state()[0])->toBe('in_progress')->and($this->scene->session()->livekit_room)->toBe($room)
        ->and($this->scene->session()->decide_until)->toBeNull()->and(CallDrop::query()->sole()->outcome)->toBe('reconnected');
});

it('row 10: says so when it was the doctor, and how long we hold', function (): void {
    $this->scene->talking(60);
    $this->scene->drop($this->scene->doctorLogin);
    $this->scene->run(30);
    $drop = CallDrop::query()->sole();

    expect($drop->party)->toBe('doctor')->and($drop->hold_until?->equalTo($this->scene->session()->decide_until))->toBeTrue()
        ->and(DB::table('notifications')->where('template_key', 'call.doctor_gone')->where('user_id', $this->scene->patient->id)->count())->toBe(1);
});

it('row 11: says it was the doctor when both went and nobody can say who was first', function (): void {
    $this->scene->talking(60);
    $this->scene->drop($this->scene->patient);
    $this->scene->drop($this->scene->doctorLogin);
    $this->scene->run(30);

    expect(CallDrop::query()->sole()->party)->toBe('doctor')->and($this->scene->state()[0])->toBe('interrupted');
});

it('row 11: keeps the question open when the empty room closes by itself', function (): void {
    $this->scene->talking(60);
    $this->scene->drop($this->scene->patient);
    $this->scene->run(15);
    $this->scene->drop($this->scene->doctorLogin);
    $this->scene->run(30);
    $this->scene->server->deleteRoom($this->scene->session()->livekit_room);
    $this->scene->run(300);

    expect($this->scene->state())->toBe(['interrupted', null, 'in_call', null])->and($this->scene->session()->end_reason)->toBe('timeout')
        ->and($this->scene->session()->decide_until)->not->toBeNull();
});

it('row 12: holds the call while the call server stands still, and gives that time back', function (): void {
    $this->scene->talking(60);
    $this->scene->server->away();
    $this->scene->run(30);
    expect($this->scene->state()[0])->toBe('interrupted');
    $this->scene->run(1170);
    // Twenty minutes of silence: nobody decides about a call it cannot see.
    expect($this->scene->state()[0])->toBe('interrupted')->and($this->scene->session()->decided_at)->toBeNull();
    $this->scene->server->away(false);
    $this->scene->run(15);

    expect($this->scene->state()[0])->toBe('in_progress')->and(CallSession::query()->count())->toBe(1);
});

it('row 12: opens a new room at once when the call server has lost its memory', function (): void {
    $this->scene->talking(60);
    $old = $this->scene->session();
    $this->scene->server->deleteRoom($old->livekit_room);
    $this->scene->run(15);
    $new = $this->scene->session();
    expect($old->refresh()->end_reason)->toBe('service_down')->and($new->attempt_no)->toBe(2)->and($new->started_at)->not->toBeNull();
    $this->scene->run(15);
    $this->scene->enter($this->scene->doctorLogin);
    $this->scene->enter($this->scene->patient);
    $this->scene->run(30);

    expect($this->scene->state()[0])->toBe('in_progress');
});

it('rows 15 and 17: "call again" is a new room with a clock of its own, and nobody answering it says nothing new', function (): void {
    $this->scene->talking(60);
    $this->scene->drop($this->scene->patient);
    $this->scene->run(60);
    $this->scene->clock->advance('10 minutes');
    $this->scene->look();
    call16_again($this->scene);
    [$old, $new] = CallSession::query()->orderBy('attempt_no')->get()->all();
    expect([$old->decision, $old->end_reason])->toBe(['called_again', 'patient_dropped'])
        ->and($new->decide_until?->equalTo($this->scene->clock->now()->addMinutes(15)))->toBeTrue();
    $this->scene->run(960);

    // Together for one minute only: the office decides.
    expect($this->scene->state())->toBe(['ended', null, 'completed', 'to_office']);
});

it('row 15: two parts of three minutes are one call of six', function (): void {
    $this->scene->talking(180);
    $this->scene->drop($this->scene->patient);
    $this->scene->run(60);
    call16_again($this->scene);
    $this->scene->enter($this->scene->doctorLogin);
    $this->scene->enter($this->scene->patient);
    $this->scene->run(195);
    expect($this->scene->state()[0])->toBe('in_progress');
    call16_end($this->scene);

    expect($this->scene->state())->toBe(['ended', 'enough', 'completed', 'enough']);
});

it('row 16: "End" while the call is held asks the question and lets the clock run', function (): void {
    $this->scene->talking(60);
    $this->scene->drop($this->scene->patient);
    $this->scene->run(30);
    $until = $this->scene->session()->decide_until;
    $this->scene->clock->advance('1 minute');
    call16_end($this->scene);

    expect($this->scene->state()[0])->toBe('interrupted')->and($this->scene->session()->decide_until?->equalTo($until))->toBeTrue();
});

it('row 17: no answer after five minutes together counts as held, unless the doctor was lost', function (string $gone, array $state): void {
    $this->scene->talking(330);
    $this->scene->drop($gone === 'patient' ? $this->scene->patient : $this->scene->doctorLogin);
    $this->scene->run(960);

    expect($this->scene->state())->toBe($state);
})->with([
    'the patient was lost' => ['patient', ['ended', 'enough', 'completed', 'enough']],
    'the doctor was lost' => ['doctor', ['ended', null, 'completed', 'to_office']],
]);

it('row 19: the office answers, and what the doctor says too late stands beside it', function (): void {
    MyBookingFixtures::basket($this->scene->bookingRow());
    $this->scene->talking(60);
    call16_end($this->scene);
    $this->scene->run(930);
    expect($this->scene->state())->toBe(['ended', null, 'completed', 'to_office']);

    // Minute 16: kept as a word, decides nothing.
    expect(call16_answer($this->scene, true))->toBeFalse()->and($this->scene->session()->doctor_statement)->toBe('enough')->and($this->scene->state()[1])->toBeNull();
    $office = OfficeFixtures::office();
    app(AnswerEnough::class)->byOffice($office, $this->scene->consultId, false, 'The patient says there was no sound.');
    expect($this->scene->state())->toBe(['ended', 'not_enough', 'completed', 'not_enough'])->and(MyBookingFixtures::debt($this->scene->bookingId)[1])->toBe('call_not_enough')
        ->and(fn () => app(AnswerEnough::class)->byOffice($office, $this->scene->consultId, true, 'Again.'))->toThrow(CallProblem::class, 'already_decided');
});

it('leaves the debt of a consult that was closed for the doctor as it is, whatever the office answers later', function (): void {
    $this->scene->talking(60);
    call16_end($this->scene);
    $this->scene->run(930);
    expect($this->scene->state()[3])->toBe('to_office')->and(app(RefundDoor::class)->owe($this->scene->bookingId, 5000, 'call_not_enough'))->toBeTrue();
    $debt = DB::table('bookings')->where('id', $this->scene->bookingId)->first(['refund_bp', 'refund_reason', 'refund_decided_at']);
    $this->scene->clock->advance('1 hour');
    app(AnswerEnough::class)->byOffice(OfficeFixtures::office(), $this->scene->consultId, true, 'The two talked long enough.');

    expect($this->scene->state()[1])->toBe('enough')
        ->and(DB::table('bookings')->where('id', $this->scene->bookingId)->first(['refund_bp', 'refund_reason', 'refund_decided_at']))->toEqual($debt)
        ->and(DB::table('audit_logs')->where('action', 'booking.refund_owed')->where('subject_id', $this->scene->bookingId)->count())->toBe(1);
});

it('row 18: "not enough" is an answer also when the part that goes back is set to nothing', function (): void {
    MessageFixtures::setting('refunds.not_enough_service_bp', 0);
    $this->scene->talking(60);
    call16_end($this->scene);
    expect(call16_answer($this->scene, false, 'The line was bad.'))->toBeTrue()
        ->and($this->scene->state())->toBe(['ended', 'not_enough', 'completed', 'not_enough'])->and(MyBookingFixtures::debt($this->scene->bookingId)[0])->toBeNull();
});

it('ends once when "End" is pressed twice, and answers nothing before the end', function (): void {
    $this->scene->talking(330);
    expect(fn () => call16_answer($this->scene, true))->toThrow(CallProblem::class, 'end_first');
    call16_end($this->scene);
    $ended = $this->scene->session()->ended_at;
    $this->scene->clock->advance('5 seconds');
    call16_end($this->scene);

    expect($this->scene->session()->ended_at?->equalTo($ended))->toBeTrue()->and(DB::table('audit_logs')->where('action', 'call.ended')->count())->toBe(1);
});

it('looks again until the room of an ended call is really gone', function (): void {
    $this->scene->talking(330);
    $this->scene->server->away();
    call16_end($this->scene);
    expect($this->scene->session()->closed_at)->toBeNull()->and($this->scene->state()[0])->toBe('ended');
    $this->scene->server->away(false);
    $this->scene->run(15);

    expect($this->scene->session()->closed_at)->not->toBeNull();
});

it('counts together only from the gate on, and nothing for a hole', function (): void {
    $this->scene->talking(60);
    $before = $this->scene->session()->together_seconds;
    expect($before)->toBeGreaterThanOrEqual(59)->toBeLessThanOrEqual(61);
    $this->scene->clock->advance('5 minutes');
    $this->scene->look();

    expect($this->scene->session()->together_seconds)->toBe($before);
});
