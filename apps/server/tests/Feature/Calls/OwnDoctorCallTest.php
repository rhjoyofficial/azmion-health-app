<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Booking\Jobs\TickInstantQueueJob;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Calls\Actions\GiveConsultDoctor;
use App\Modules\Calls\Actions\Room\AskToken;
use App\Modules\Calls\Actions\Room\StartCall;
use App\Modules\Calls\Events\ConsultCallStarted;
use App\Modules\Calls\Events\ConsultMoved;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Support\CallProblem;
use App\Modules\Payments\Jobs\SettleBookingDebtsJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\CallScene;
use Tests\Support\MyBookingFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\QueueFixtures as Q;

uses(RefreshDatabase::class);

/*
 * One human cannot sit on both sides of a call (plan-WP-12 decision 50). The booking asks for it; the care of the patient may be given to
 * their doctor after the payment, so the call asks once more when it opens: at "Start" and at the place of whoever comes in. Then there is
 * no call and everything goes back. A call that has begun is never cut off.
 */

// That a debt becomes a refund is tested with WP-13; here counts that it is asked for, once.
beforeEach(fn () => Queue::fake([SettleBookingDebtsJob::class, TickInstantQueueJob::class]));

/** @return array{0: string, 1: string|null} the word of the refusal and its sentence */
function own16_no(Closure $work): array
{
    app()->forgetScopedInstances();
    try {
        $work();
    } catch (CallProblem|BookingProblem $e) {
        return [$e->problem, $e->words()];
    }

    return ['let in', null];
}

/** @return array{0: string, 1: string|null} */
function own16_ask(CallScene $scene, User $user): array
{
    return own16_no(fn () => app(AskToken::class)->handle($user, $scene->consultId));
}

/** @return array{0: string, 1: string|null} */
function own16_start(CallScene $scene): array
{
    return own16_no(fn () => app(StartCall::class)->handle($scene->doctorLogin, $scene->consultId));
}

/** @return array{0: string, 1: string} */
function own16_refusal(): array
{
    return ['cannot_take_place', __('call_errors.cannot_take_place')];
}

/** After the payment the patient gives the care of themselves to their doctor, who is a patient too. @param list<string> $scopes */
function own16_care(CallScene $scene, array $scopes = ['consults', 'consult_on_behalf']): User
{
    $carer = BookingFixtures::caregiver($scene->person, $scopes);
    $scene->doctorIsAlso($carer);

    return $carer;
}

function own16_calledOff(CallScene $scene): void
{
    expect(array_slice($scene->state(), 0, 3))->toBe(['cancelled', null, 'cancelled'])
        ->and(array_slice(MyBookingFixtures::debt($scene->bookingId), 0, 2))->toBe([10000, 'call_not_started'])
        ->and(CallSession::query()->where('consult_id', $scene->consultId)->whereNull('ended_at')->count())->toBe(0)
        ->and(CallParticipant::query()->where('connected', true)->count())->toBe(0);
    Queue::assertPushed(SettleBookingDebtsJob::class, 1);
}

describe('a booked consult', function (): void {
    beforeEach(function (): void {
        $this->scene = CallScene::booked();
        MyBookingFixtures::basket($this->scene->bookingRow());
    });

    it('gives nobody the first place, whoever asks and whatever the link opens, and everything goes back', function (string $who, array $scopes): void {
        $carer = own16_care($this->scene, $scopes);
        $slot = (string) $this->scene->bookingRow()->slot_id;
        $user = ['patient' => $this->scene->patient, 'doctor' => $this->scene->doctorLogin, 'the doctor as a caregiver' => $carer][$who];

        expect(own16_ask($this->scene, $user))->toBe(own16_refusal())
            ->and(CallSession::query()->count())->toBe(0)
            ->and(CalendarFixtures::state($slot)[0])->toBe('open');
        own16_calledOff($this->scene);
    })->with([
        'the patient' => ['patient', ['consults']],
        'the doctor' => ['doctor', ['prescriptions']],
        'the doctor with the login of a caregiver' => ['the doctor as a caregiver', ['consults', 'consult_on_behalf']],
    ]);

    it('knows the doctor who is the patient, and the doctor whose child it is', function (bool $child): void {
        $scene = $child ? CallScene::booked(child: true) : $this->scene;
        $scene->doctorIsAlso($scene->patient);

        expect(own16_ask($scene, $scene->patient))->toBe(own16_refusal());
        own16_calledOff($scene);
    })->with(['the patient' => false, 'the child' => true]);

    it('does not start when the care was given while both waited in the room, takes both out and tells the pages', function (): void {
        $this->scene->clock->set(CalendarFixtures::at(CallScene::AT));
        $this->scene->enter($this->scene->doctorLogin);
        $this->scene->enter($this->scene->patient);
        $this->scene->run(15);
        own16_care($this->scene);
        Event::fake([ConsultMoved::class]);
        $room = $this->scene->session()->livekit_room;

        expect(own16_start($this->scene))->toBe(own16_refusal())
            ->and($this->scene->session())->started_at->toBeNull()->gate_opened_at->toBeNull()->closed_at->not->toBeNull()
            ->and($this->scene->server->look($room))->toBeNull()
            ->and(CallParticipant::query()->pluck('removed_reason')->unique()->all())->toBe(['call_over']);
        own16_calledOff($this->scene);
        Event::assertDispatched(ConsultMoved::class, fn (ConsultMoved $told): bool => $told->consultId === $this->scene->consultId && $told->status === 'cancelled');
    });

    it('does not open the gate when the care was given after "Start", before the patient was connected: the look calls it off by itself', function (): void {
        $this->scene->clock->set(CalendarFixtures::at(CallScene::AT));
        $this->scene->enter($this->scene->doctorLogin);
        $this->scene->run(15);
        $this->scene->start();
        // On the way in: the place is given, and no look has seen the patient yet.
        $this->scene->enter($this->scene->patient);
        own16_care($this->scene);
        $session = $this->scene->session();
        expect($session->started_at)->not->toBeNull()->and($session->gate_opened_at)->toBeNull();
        Exceptions::fake()->throwOnReport();
        Event::fake([ConsultMoved::class, ConsultCallStarted::class]);
        $this->scene->run(15);

        expect($this->scene->session())->id->toBe($session->id)->gate_opened_at->toBeNull()->end_reason->toBe('before_gate')->closed_at->not->toBeNull()
            ->and($this->scene->server->look($session->livekit_room))->toBeNull()
            ->and($this->scene->server->askedFor('allow'))->toBe([])
            ->and($this->scene->consultRow()->started_at)->toBeNull()
            ->and(DB::table('audit_logs')->where('action', 'call.called_off')->pluck('reason')->all())->toBe(['own_doctor']);
        own16_calledOff($this->scene);
        Event::assertDispatched(ConsultMoved::class, fn (ConsultMoved $told): bool => $told->status === 'cancelled');
        Event::assertNotDispatched(ConsultCallStarted::class);
        // The next look finds nothing more to do.
        $this->scene->run(30);
        own16_calledOff($this->scene);
    });

    it('waits for nobody when the care was given after "Start" and the patient has not come: nobody is judged absent', function (): void {
        $this->scene->clock->set(CalendarFixtures::at(CallScene::AT));
        $this->scene->enter($this->scene->doctorLogin);
        $this->scene->run(15);
        $this->scene->start();
        own16_care($this->scene);
        $this->scene->run(15);

        own16_calledOff($this->scene);
    });

    it('says the same to both sides, and never why; the office finds the reason in the log', function (): void {
        own16_care($this->scene);
        $first = own16_ask($this->scene, $this->scene->patient);

        expect($first[1])->not->toContain('call_errors')
            ->and(own16_ask($this->scene, $this->scene->doctorLogin)[0])->toBe('call_over')
            ->and(own16_start($this->scene)[0])->toBe('call_over')
            ->and(Q::told('booking.cancelled'))->toBe(1)
            ->and(DB::table('audit_logs')->where('action', 'call.called_off')->where('subject_id', $this->scene->consultId)->pluck('reason')->all())->toBe(['own_doctor'])
            ->and(DB::table('audit_logs')->where('action', 'booking.cancelled')->where('subject_id', $this->scene->bookingId)->value('reason'))->toBeNull();
    });

    it('never cuts off a call that has begun, and lets both back in after a break', function (): void {
        $this->scene->talking(60);
        own16_care($this->scene);
        expect(own16_ask($this->scene, $this->scene->patient)[0])->toBe('let in');
        $this->scene->drop($this->scene->patient);
        $this->scene->run(60);
        $this->scene->enter($this->scene->patient);
        $this->scene->run(60);

        expect($this->scene->state()[0])->toBe('in_progress')->and($this->scene->state()[2])->toBe('in_call')
            ->and(MyBookingFixtures::debt($this->scene->bookingId)[0])->toBeNull();
    });

    it('lets everybody else in: another caregiver, papers that were shared with the doctor, a link of the doctor that has ended', function (): void {
        BookingFixtures::caregiver($this->scene->person, ['consults']);
        [$doctorAsPatient, $doctorPerson] = BookingFixtures::signedUp();
        PeopleFixtures::adult(PeopleFixtures::group($doctorPerson), $this->scene->person);
        PeopleFixtures::share($this->scene->person, $doctorAsPatient, ['prescriptions']);
        $this->scene->doctorIsAlso($doctorAsPatient);
        expect(own16_ask($this->scene, $this->scene->patient)[0])->toBe('let in');

        $ended = own16_care($this->scene);
        DB::table('access_grants')->where('grantee_id', $ended->id)->update(['revoked_at' => now()]);
        DB::table('caregiver_links')->where('caregiver_user_id', $ended->id)->update(['status' => 'revoked', 'revoked_at' => now()]);

        expect(own16_ask($this->scene, $this->scene->patient)[0])->toBe('let in')
            ->and(own16_ask($this->scene, $this->scene->doctorLogin)[0])->toBe('let in');
    });
});

describe('"a doctor now"', function (): void {
    it('ends the place in the line, frees the seat and gives everything back', function (bool $isStart): void {
        $scene = CallScene::fromTheLine();
        MyBookingFixtures::basket($scene->bookingRow());
        if ($isStart) {
            $scene->enter($scene->doctorLogin);
            $scene->enter($scene->patient);
        }
        own16_care($scene);

        expect($isStart ? own16_start($scene) : own16_ask($scene, $scene->patient))->toBe(own16_refusal())
            ->and([...Q::state($scene->bookingRow()), Q::seat($scene->shift, $scene->doctor)])->toBe(['cancelled', 'left', 'call_not_started 10000', 'cancelled', 'available']);
        own16_calledOff($scene);
    })->with(['at the first place' => false, 'at "Start"' => true]);

    it('is given no doctor who acts for the patient, by whatever way, in words that name no reason', function (): void {
        $scene = CallScene::fromTheLine();
        own16_care($scene, ['prescriptions']);
        $before = $scene->consultRow()->getAttributes();

        expect(own16_no(fn () => DB::transaction(fn () => app(GiveConsultDoctor::class)->handle($scene->bookingId, $scene->doctor->id, $scene->shift->id, 'first'))))
            ->toBe(['own_doctor', __('booking_errors.own_doctor_other')])
            ->and($scene->consultRow()->getAttributes())->toEqual($before);
    });
});
