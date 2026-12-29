<?php

declare(strict_types=1);

use App\Modules\Booking\Contracts\CallPresence;
use App\Modules\Booking\Contracts\Presence;
use App\Modules\Calls\Actions\Room\EndCall;
use App\Modules\Calls\Actions\Room\TellTried;
use App\Modules\Calls\Enums\TriedReason;
use App\Modules\Calls\Models\CallInvite;
use App\Modules\Calls\Models\CallLookState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\CalendarFixtures;
use Tests\Support\CallScene;
use Tests\Support\MessageFixtures;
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
