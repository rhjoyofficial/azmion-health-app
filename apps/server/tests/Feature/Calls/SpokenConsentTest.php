<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Actions\Consent\HearConsultConsent;
use App\Modules\Accounts\Models\ConsentRecord;
use App\Modules\Booking\Actions\Booking\GiveBookingConsent;
use App\Modules\Calls\Actions\Consent\AgreeByVoice;
use App\Modules\Calls\Actions\Consent\ConfirmSpokenConsent;
use App\Modules\Calls\Actions\Consent\TakeConsentBack;
use App\Modules\Calls\Actions\Room\CallAgain;
use App\Modules\Calls\Actions\Room\EndCall;
use App\Modules\Calls\Jobs\BringBackupInJob;
use App\Modules\Calls\Jobs\SealTrackJob;
use App\Modules\Calls\Models\Recording;
use App\Modules\Calls\Models\RecordingTrack;
use App\Modules\Calls\Support\CallProblem;
use App\Modules\Calls\Support\LiveKit\Recorder;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\CallScene;
use Tests\Support\FakeRecorder;
use Tests\Support\MyBookingFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PeopleFixtures;

uses(RefreshDatabase::class);

/*
 * plan-WP-16 decision 24 and "Every end" rows 5 and 13: a yes given by voice. Nothing is recorded before "Patient agreed", the consult
 * waits until "Confirmed", every other end is a no with everything back, and the evidence says who gave it, who heard it and where.
 */

/** A child whose parent booked and gave no consent yet; both are in, the doctor has pressed "Start". */
function voice16_talk(string $mode = 'audio_video'): CallScene
{
    $scene = CallScene::booked(agreed: false, child: true);
    DB::table('consults')->where('id', $scene->consultId)->update(['recording_mode' => $mode]);
    FakeRecorder::bind($scene->server);
    $scene->clock->set(CalendarFixtures::at(CallScene::AT));
    $scene->enter($scene->doctorLogin);
    $scene->enter($scene->patient);
    $scene->run(15);
    $scene->clock->advance('1 second');
    $scene->start();

    return $scene;
}

function voice16_step(CallScene $scene, string $action): void
{
    // Nobody presses in the very second in which the room was looked at: the second look of one second is left out.
    $scene->clock->advance('1 second');
    app()->forgetScopedInstances();
    app($action)->handle($scene->doctorLogin, $scene->consultId);
}

/** The job of every minute: it stops and drops what a room left behind. */
function voice16_minute(): void
{
    app()->forgetScopedInstances();
    app()->call([new BringBackupInJob, 'handle']);
}

/** @return list<mixed> consult, booking, end of the room, consents */
function voice16_state(CallScene $scene): array
{
    return [$scene->state()[0], $scene->state()[2], $scene->session()->end_reason, ConsentRecord::query()->where('consult_id', $scene->consultId)->count()];
}

function voice16_url(CallScene $scene, bool $isDoctor, string $end = ''): string
{
    return $isDoctor ? "/console/consults/{$scene->consultId}/call{$end}" : "/app/people/{$scene->person->id}/consults/{$scene->consultId}/call{$end}";
}

// What is sealed afterwards has tests of its own (SealTest).
beforeEach(fn () => Queue::fake([SealTrackJob::class, BringBackupInJob::class]));

it('lets the two talk about the consent, records nothing, and the consult waits', function (): void {
    $scene = voice16_talk();
    $scene->run(60);
    $session = $scene->session();

    expect($session->gate_reason)->toBe('consent_talk')->and($scene->state()[0])->toBe('waiting')->and($scene->state()[2])->toBe('confirmed')
        ->and(RecordingTrack::query()->count())->toBe(0)->and(Recording::query()->count())->toBe(0)
        ->and((int) $session->gate_opened_at->diffInSeconds($session->consent_until))->toBe(300)
        ->and($scene->server->look($session->livekit_room)?->find($scene->place($scene->patient)->livekit_identity)?->rights->mayHear)->toBeTrue();
});

it('records from "Patient agreed" on, and "Confirmed" writes the evidence and begins the consult', function (): void {
    $scene = voice16_talk();
    $scene->run(60);
    voice16_step($scene, AgreeByVoice::class);
    expect($scene->state()[0])->toBe('waiting')->and(RecordingTrack::query()->where('kind', 'audio')->pluck('status')->unique()->all())->toBe(['active'])
        ->and((int) $scene->session()->consent_agreed_at->diffInSeconds($scene->session()->consent_until))->toBe(120);

    $scene->run(30);
    voice16_step($scene, ConfirmSpokenConsent::class);
    $consent = ConsentRecord::query()->where('consult_id', $scene->consultId)->sole();
    $session = $scene->session();
    expect($consent->only(['method', 'action', 'context', 'given_by_user_id', 'heard_by_doctor_id', 'person_id']))->toBe([
        'method' => 'doctor_verbal', 'action' => 'given', 'context' => 'consult', 'given_by_user_id' => $scene->patient->id, 'heard_by_doctor_id' => $scene->doctor->id, 'person_id' => $scene->person->id,
    ])->and($consent->recording_offset_ms)->toBeGreaterThanOrEqual(0)->toBeLessThan(30_000)
        ->and($scene->consultRow()->consent_record_id)->toBe($consent->id)->and($scene->state()[0])->toBe('in_progress')->and($scene->state()[2])->toBe('in_call')
        ->and($session->gate_reason)->toBe('recording')->and($session->together_seconds)->toBe(0)->and($session->gate_opened_at->equalTo($session->consent_confirmed_at))->toBeTrue();

    // Pressed twice: one row of evidence.
    voice16_step($scene, ConfirmSpokenConsent::class);
    expect(ConsentRecord::query()->where('consult_id', $scene->consultId)->count())->toBe(1);
});

it('keeps only the sound of the consent when the consult is not recorded', function (): void {
    $scene = voice16_talk('off');
    voice16_step($scene, AgreeByVoice::class);
    expect(RecordingTrack::query()->pluck('kind')->unique()->all())->toBe(['audio']);
    $scene->run(30);
    voice16_step($scene, ConfirmSpokenConsent::class);
    $scene->run(15);

    expect($scene->session()->gate_reason)->toBe('mode_off')->and($scene->state()[0])->toBe('in_progress')
        ->and(RecordingTrack::query()->pluck('status')->unique()->all())->toBe(['sealing'])->and(Recording::query()->sole()->mode)->toBe('audio_only')
        ->and(Recording::query()->sole()->keep_from_ms)->toBe(ConsentRecord::query()->where('consult_id', $scene->consultId)->sole()->recording_offset_ms);
});

it('is a no when a clock runs out, when somebody stays away, and when the doctor ends', function (Closure $do): void {
    $scene = voice16_talk();
    $do($scene);
    $scene->look();
    voice16_minute();

    expect(voice16_state($scene))->toBe(['cancelled', 'cancelled', 'consent_refused', 0])
        ->and(array_slice(MyBookingFixtures::debt($scene->bookingId), 0, 2))->toBe([10000, 'consent_refused'])
        ->and(Recording::query()->whereNot('status', 'deleted')->count())->toBe(0)->and(RecordingTrack::query()->whereNot('status', 'deleted')->count())->toBe(0);
})->with([
    'five minutes of talk' => [fn (CallScene $scene) => $scene->run(315)],
    'agreed, and never confirmed' => [function (CallScene $scene): void {
        voice16_step($scene, AgreeByVoice::class);
        $scene->run(135);
    }],
    'the patient has gone' => [function (CallScene $scene): void {
        voice16_step($scene, AgreeByVoice::class);
        $scene->drop($scene->patient);
        $scene->run(135);
    }],
    'the doctor ends' => [function (CallScene $scene): void {
        voice16_step($scene, AgreeByVoice::class);
        app()->forgetScopedInstances();
        app(EndCall::class)->byDoctor($scene->consultId, $scene->doctorLogin);
    }],
]);

it('gives the time back in which our call server stood still', function (): void {
    $scene = voice16_talk();
    $until = $scene->session()->consent_until;
    $scene->server->away();
    $scene->run(240);
    $scene->server->away(false);
    $scene->run(15);

    expect($scene->state()[0])->toBe('waiting')->and($scene->session()->consent_until->greaterThan($until->addSeconds(200)))->toBeTrue();
});

it('confirms nothing that is not on the recording', function (): void {
    $scene = voice16_talk();
    expect(fn () => voice16_step($scene, ConfirmSpokenConsent::class))->toThrow(CallProblem::class, 'no_consent_talk');
    app(Recorder::class)->away();
    voice16_step($scene, AgreeByVoice::class);
    $scene->run(45);
    expect(fn () => voice16_step($scene, ConfirmSpokenConsent::class))->toThrow(CallProblem::class, 'consent_not_heard')
        ->and($scene->session()->recorder_waived_at)->toBeNull();

    app(Recorder::class)->away(false);
    $scene->run(30);
    voice16_step($scene, ConfirmSpokenConsent::class);
    expect($scene->state()[0])->toBe('in_progress');
});

it('shuts this way when there is no room for the proof', function (): void {
    $scene = voice16_talk();
    FakeRecorder::free(1);

    expect(fn () => voice16_step($scene, AgreeByVoice::class))->toThrow(CallProblem::class, 'recorder_not_ready')->and($scene->session()->consent_agreed_at)->toBeNull();
});

it('begins the consult as well when the consent is ticked during the talk', function (): void {
    $scene = voice16_talk();
    app()->forgetScopedInstances();
    app(GiveBookingConsent::class)->handle($scene->patient, $scene->person->id, $scene->bookingId, 1, 'en');
    $scene->run(30);

    expect($scene->session()->gate_reason)->toBe('recording')->and($scene->state()[0])->toBe('in_progress')
        ->and(ConsentRecord::query()->where('consult_id', $scene->consultId)->sole()->method)->toBe('in_app_tick');
});

it('hears only a yes of somebody who may give it', function (): void {
    CallScene::world();
    [$patient, $person] = BookingFixtures::signedUp();
    $child = BookingFixtures::child($person);
    PeopleFixtures::sync($person);
    $caregiver = BookingFixtures::caregiver($person, ['consults', 'consult_on_behalf']);
    $hear = app(HearConsultConsent::class);

    expect($hear->giver($person->id, collect([$patient]), false)?->id)->toBe($patient->id)
        // The patient sits beside the caregiver who holds the phone.
        ->and($hear->giver($person->id, collect([$caregiver]), false)?->id)->toBe($patient->id)
        ->and($hear->giver($child->id, collect([$patient]), true)?->id)->toBe($patient->id)
        ->and($hear->giver($child->id, collect([$caregiver]), true))->toBeNull()
        ->and($hear->giver($child->id, collect(), false))->toBeNull();
});

it('ends the call when the consent is taken back, and nobody calls again', function (string $by, array $evidence): void {
    $scene = CallScene::booked();
    FakeRecorder::bind($scene->server);
    $scene->talking(400);
    $user = $by === 'doctor' ? $scene->doctorLogin : $scene->patient;
    app()->forgetScopedInstances();
    app(TakeConsentBack::class)->handle($user, $scene->consultId);

    $taken = ConsentRecord::query()->where('consult_id', $scene->consultId)->where('action', 'withdrawn')->sole();
    expect([$scene->state()[0], $scene->session()->end_reason])->toBe(['interrupted', 'consent_withdrawn'])
        ->and([$taken->method, $taken->heard_by_doctor_id !== null, $taken->given_by_user_id])->toBe([...$evidence, $scene->patient->id])
        ->and(fn () => app(CallAgain::class)->handle($scene->doctorLogin, $scene->consultId))->toThrow(CallProblem::class, 'consent_withdrawn');
    voice16_minute();
    expect(app(Recorder::class)->running())->toBe([]);

    // Not enough for "held", although they talked long enough: the office looks.
    $scene->run(960);
    expect($scene->state())->toBe(['ended', null, 'completed', 'to_office']);
})->with(['the patient' => ['patient', ['in_app_tick', false]], 'the doctor' => ['doctor', ['doctor_verbal', true]]]);

it('takes nothing back before the consult has begun, and nothing from a guest', function (): void {
    $scene = CallScene::booked();
    FakeRecorder::bind($scene->server);
    $scene->clock->set(CalendarFixtures::at(CallScene::AT));
    $scene->enter($scene->patient);
    expect(fn () => app(TakeConsentBack::class)->handle($scene->patient, $scene->consultId))->toThrow(CallProblem::class, 'not_started');
    $listener = BookingFixtures::caregiver($scene->person, ['consults']);
    $scene->talking(30);
    app()->forgetScopedInstances();

    expect(fn () => app(TakeConsentBack::class)->handle($listener, $scene->consultId))->toThrow(CallProblem::class, 'only_patient_side')->and($scene->state()[0])->toBe('in_progress');
});

it('says on both pages what step it is, over the addresses of the call', function (): void {
    $scene = voice16_talk();
    $ask = function (User $user, bool $isDoctor, string $method, string $end, array $body = []) use ($scene) {
        $scene->clock->advance('1 second');
        app()->forgetScopedInstances();
        OfficeFixtures::signIn($user, $isDoctor ? Surface::Console : Surface::PatientWeb);

        return $this->flushHeaders()->json($method, voice16_url($scene, $isDoctor, $end), $body, ['Idempotency-Key' => (string) Str::uuid7()]);
    };
    $ask($scene->patient, false, 'GET', '/state')->assertOk()->assertJsonPath('waitsFor', 'consent')->assertJsonPath('consentTalk.step', 'talk')->assertJsonPath('recording', null);
    $ask($scene->doctorLogin, true, 'POST', '/spoken-consent', ['step' => 'nonsense'])->assertUnprocessable();
    $ask($scene->doctorLogin, true, 'POST', '/spoken-consent', ['step' => 'agreed'])->assertOk()->assertJsonPath('state.consentTalk.step', 'recorded')->assertJsonPath('state.recording', 'runs')->assertJsonPath('state.doctor.byVoice', true);
    $ask($scene->doctorLogin, true, 'POST', '/spoken-consent', ['step' => 'confirmed'])->assertOk()->assertJsonPath('state.status', 'in_progress')->assertJsonPath('state.consentTalk', null);
    $ask($scene->doctorLogin, true, 'POST', '/spoken-consent', ['step' => 'refused'])->assertConflict()->assertJsonPath('code', 'no_consent_talk');
    $ask($scene->patient, false, 'POST', '/consent/take-back')->assertOk()->assertJsonPath('state.status', 'interrupted');
});

it('is a no when the doctor says so', function (): void {
    $scene = voice16_talk();
    app()->forgetScopedInstances();
    app(EndCall::class)->refusedByVoice($scene->consultId, $scene->doctorLogin);

    expect(voice16_state($scene))->toBe(['cancelled', 'cancelled', 'consent_refused', 0]);
});
