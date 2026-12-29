<?php

declare(strict_types=1);

use App\Modules\Booking\Contracts\CallPresence;
use App\Modules\Booking\Contracts\Presence;
use App\Modules\Calls\Actions\Room\EndCall;
use App\Modules\Calls\Actions\Room\TellTried;
use App\Modules\Calls\Enums\CallRole;
use App\Modules\Calls\Enums\TriedReason;
use App\Modules\Calls\Http\Support\CallState;
use App\Modules\Calls\Models\CallInvite;
use App\Modules\Calls\Models\CallLookState;
use App\Modules\Calls\Support\CallNotices;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\CalendarFixtures;
use Tests\Support\CallScene;
use Tests\Support\MessageFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PeopleFixtures;

uses(RefreshDatabase::class);

/*
 * plan-WP-16 decision 11: who was there. The answer moves money, so it says "missing" only when every minute of the judged time was seen,
 * and "unknown" whenever our own side could be the reason.
 */

function call16_there(CallScene $scene): Presence
{
    app()->forgetScopedInstances();

    return app(CallPresence::class)->of($scene->bookingId);
}

beforeEach(function (): void {
    $this->scene = CallScene::booked();
    $this->toStart = function (): void {
        $this->scene->clock->set(CalendarFixtures::at(CallScene::AT));
        $this->scene->look();
    };
});

it('says who is missing when every look was good', function (): void {
    ($this->toStart)();
    $this->scene->enter($this->scene->doctorLogin);
    $this->scene->run(600);
    expect(call16_there($this->scene))->toBe(Presence::PatientMissing);
    $this->scene->enter($this->scene->patient);
    $this->scene->run(15);

    expect(call16_there($this->scene))->toBe(Presence::Both);
});

it('says that the doctor is missing when only the patient waits', function (): void {
    ($this->toStart)();
    $this->scene->enter($this->scene->patient);
    $this->scene->run(600);

    expect(call16_there($this->scene))->toBe(Presence::DoctorMissing);
});

it('says nothing before the start', function (): void {
    $this->scene->enter($this->scene->patient);
    $this->scene->run(60);

    expect(call16_there($this->scene))->toBe(Presence::Unknown);
});

it('does not count whoever was only there before the start', function (): void {
    $this->scene->enter($this->scene->doctorLogin);
    $this->scene->run(60);
    $this->scene->drop($this->scene->doctorLogin);
    $this->scene->run(15);
    $this->scene->enter($this->scene->patient);
    $this->scene->run(1200);

    expect(call16_there($this->scene))->toBe(Presence::DoctorMissing);
});

it('counts a guest for nobody', function (): void {
    ($this->toStart)();
    $guest = PeopleFixtures::patient('Uncle Kamal')[0];
    CallInvite::factory()->create(['consult_id' => $this->scene->consultId, 'invited_user_id' => $guest->id, 'accepted_at' => now(), 'terms_version' => 1, 'invited_by' => $this->scene->patient->id]);
    $this->scene->enter($this->scene->doctorLogin);
    $this->scene->enter($guest);
    $this->scene->run(600);

    expect(call16_there($this->scene))->toBe(Presence::PatientMissing);
});

it('says "unknown" for whoever asked for a place and was never seen', function (): void {
    ($this->toStart)();
    $this->scene->enter($this->scene->doctorLogin);
    $this->scene->enter($this->scene->patient);
    $this->scene->drop($this->scene->patient);
    $this->scene->run(600);

    expect(call16_there($this->scene))->toBe(Presence::Unknown);
});

it('says "unknown" for whoever told us that they could not come in', function (): void {
    ($this->toStart)();
    app(TellTried::class)->handle($this->scene->doctorLogin, $this->scene->consultId, TriedReason::NoMicrophone);
    $this->scene->enter($this->scene->patient);
    $this->scene->run(600);

    expect(call16_there($this->scene))->toBe(Presence::Unknown);
});

it('says "unknown" when the call server was away for longer than a minute', function (): void {
    ($this->toStart)();
    $this->scene->enter($this->scene->patient);
    $this->scene->run(120);
    $this->scene->server->away();
    $this->scene->run(75);
    expect(call16_there($this->scene))->toBe(Presence::Unknown);
    $this->scene->server->away(false);
    $this->scene->run(600);

    expect(call16_there($this->scene))->toBe(Presence::Unknown)->and(DB::table('call_look_gaps')->where('reason', 'silent')->count())->toBe(1);
});

it('says "unknown" when our own job stood still, also after one good look', function (): void {
    ($this->toStart)();
    $this->scene->enter($this->scene->patient);
    $this->scene->run(60);
    $this->scene->clock->advance('13 minutes');
    expect(call16_there($this->scene))->toBe(Presence::Unknown);
    $this->scene->look();

    expect(call16_there($this->scene))->toBe(Presence::Unknown);
});

it('says "unknown" when the door was shut for one minute', function (): void {
    ($this->toStart)();
    $this->scene->enter($this->scene->patient);
    $this->scene->run(60);
    MessageFixtures::setting('calls.enabled', false);
    $this->scene->run(60);
    MessageFixtures::setting('calls.enabled', true);
    $this->scene->run(600);

    expect(call16_there($this->scene))->toBe(Presence::Unknown)
        ->and(DB::table('call_look_gaps')->where('reason', 'door_shut')->whereNotNull('ended_at')->count())->toBe(1);
});

it('does not see a dead browser in the list of a call server that started anew', function (): void {
    ($this->toStart)();
    $this->scene->enter($this->scene->patient);
    $this->scene->enter($this->scene->doctorLogin);
    $this->scene->run(60);
    $this->scene->server->startAnew();
    $this->scene->run(15);

    expect($this->scene->place($this->scene->patient)->connected)->toBeFalse();
});

it('is not told by one call server about the rooms of another', function (): void {
    ($this->toStart)();
    $this->scene->enter($this->scene->patient);
    $this->scene->run(60);
    CallLookState::query()->create(['node' => 'other', 'last_good_at' => now()->subHour()]);
    $this->scene->run(300);

    expect(call16_there($this->scene))->toBe(Presence::DoctorMissing);
    // Our own look is gone, and the other server was looked at a moment ago.
    DB::table('call_look_state')->where('node', '<>', 'other')->delete();
    DB::table('call_look_state')->update(['last_good_at' => now()]);
    expect(call16_there($this->scene))->toBe(Presence::Unknown);
});

it('leaves it to the office when the patient went while the doctor was there', function (): void {
    ($this->toStart)();
    $this->scene->enter($this->scene->doctorLogin);
    $this->scene->enter($this->scene->patient);
    $this->scene->run(60);
    $this->scene->drop($this->scene->patient);
    $this->scene->run(1200);

    expect(call16_there($this->scene))->toBe(Presence::Unknown);
});

it('gives the doctor five minutes to come back before the doctor is missing', function (string $how): void {
    ($this->toStart)();
    $this->scene->enter($this->scene->doctorLogin);
    $this->scene->enter($this->scene->patient);
    $this->scene->run(60);
    $how === 'end' ? app(EndCall::class)->byDoctor($this->scene->consultId, $this->scene->doctorLogin) : $this->scene->drop($this->scene->doctorLogin);
    $this->scene->run(240);
    expect(call16_there($this->scene))->toBe(Presence::Both);
    $this->scene->run(90);

    expect(call16_there($this->scene))->toBe(Presence::DoctorMissing);
})->with(['the doctor went first' => ['drop'], 'the doctor ended before the gate' => ['end']]);

it('answers "both" for a consult whose call has begun', function (): void {
    expect(call16_there($this->scene->talking(30)))->toBe(Presence::Both);
});

/*
 * The call before runs late (plan-WP-16 decision 11, added 30 Dec): the doctor of this booking still talks with the patient before, or
 * did a moment ago. That is nobody's no-show, for `noshow.doctor_busy_extra_minutes` after the grace of the doctor and no longer.
 */
describe('a doctor who is still in the call before', function (): void {
    beforeEach(function (): void {
        $this->before = $this->scene->before();
        $this->before->talking();
        $this->before->until('2027-01-15 12:55');
        $this->scene->enter($this->scene->patient);
        $this->waits = function (CallRole $role = CallRole::Patient): ?string {
            app()->forgetScopedInstances();
            $who = $role === CallRole::Patient ? $this->scene->patient : $this->scene->doctorLogin;

            return app(CallState::class)->of($this->scene->consultRow(), $who->id, $role)['waitsFor'];
        };
    });

    it('is not missing for twenty minutes, and is after them', function (): void {
        $this->before->until('2027-01-15 13:06');
        expect(call16_there($this->scene))->toBe(Presence::Unknown);
        $this->before->until('2027-01-15 13:19:59');
        expect(call16_there($this->scene))->toBe(Presence::Unknown);
        $this->before->until('2027-01-15 13:20');

        expect(call16_there($this->scene))->toBe(Presence::DoctorMissing);
    });

    it('has their own grace to come over when the call before ends, and is missing after it', function (): void {
        $this->before->until('2027-01-15 13:08');
        app(EndCall::class)->byDoctor($this->before->consultId, $this->before->doctorLogin);
        $this->before->until('2027-01-15 13:12:59');
        expect(call16_there($this->scene))->toBe(Presence::Unknown)->and(($this->waits)())->toBe('doctor_late');
        $this->before->until('2027-01-15 13:13');

        expect(call16_there($this->scene))->toBe(Presence::DoctorMissing);
    });

    it('is missing after twenty minutes also when the call before has only just ended', function (): void {
        $this->before->until('2027-01-15 13:18');
        app(EndCall::class)->byDoctor($this->before->consultId, $this->before->doctorLogin);
        $this->before->until('2027-01-15 13:20');

        expect(call16_there($this->scene))->toBe(Presence::DoctorMissing);
    });

    it('holds no booking by sitting alone in the other room', function (): void {
        $this->before->until('2027-01-15 13:04');
        $this->before->drop($this->before->patient);
        $this->before->until('2027-01-15 13:06');

        expect($this->before->consultRow()->status)->toBe('interrupted')->and(call16_there($this->scene))->toBe(Presence::DoctorMissing);
    });

    it('is missing as before when the setting is nothing', function (): void {
        MessageFixtures::setting('noshow.doctor_busy_extra_minutes', 0);
        $this->before->until('2027-01-15 13:06');

        expect(call16_there($this->scene))->toBe(Presence::DoctorMissing)->and(($this->waits)())->toBe('doctor');
    });

    it('tells the patient that the doctor is late, and nothing about another patient', function (): void {
        $this->before->until('2027-01-15 12:59');
        expect(($this->waits)())->toBe('doctor');
        $this->before->until('2027-01-15 13:01');
        expect(($this->waits)())->toBe('doctor_late')->and(($this->waits)(CallRole::Doctor))->toBe('doctor');
        $this->before->until('2027-01-15 13:20');

        expect(($this->waits)())->toBe('doctor');
    });
});

it('is missing when the doctor has only opened another room, without a patient', function (): void {
    $before = $this->scene->before();
    $before->clock->set(CalendarFixtures::at('2027-01-15 12:45'));
    $before->enter($before->doctorLogin);
    $before->until('2027-01-15 12:55');
    $this->scene->enter($this->scene->patient);
    $before->until('2027-01-15 13:06');

    expect(call16_there($this->scene))->toBe(Presence::DoctorMissing);
});

it('calls the office for an unknown presence only when nobody can be waiting any more', function (): void {
    OfficeFixtures::office();
    $told = fn (): int => DB::table('notifications')->where('template_key', CallNotices::OFFICE_WAITS)->count();
    ($this->toStart)();
    $this->scene->clock->advance('5 minutes');
    // Nobody looked in the first minutes: unknown for good. Told after the longest grace (30) and the longest a doctor may be late (15).
    $this->scene->until('2027-01-15 13:44');
    expect(call16_there($this->scene))->toBe(Presence::Unknown)->and($told())->toBe(0);
    $this->scene->until('2027-01-15 13:46');

    expect($told())->toBeGreaterThan(0);
});
