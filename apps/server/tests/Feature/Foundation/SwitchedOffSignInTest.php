<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\Person;
use App\Modules\Foundation\Actions\IssueTicket;
use App\Modules\Foundation\Actions\LockAccount;
use App\Modules\Foundation\Actions\UnlockAccount;
use App\Modules\Foundation\Models\UserTwoFactor;
use App\Modules\Foundation\SignIn\DeviceInfo;
use App\Modules\Foundation\SignIn\SignInFlow;
use App\Modules\Foundation\SignIn\SignInStep;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\CodeProblem;
use App\Modules\Foundation\Support\PinHasher;
use App\Modules\Foundation\Support\TicketKind;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Support\DeletionFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\FlowsFixtures;

/*
 * plan-WP-08 decision 51 (CR-28): the sign-in of a person whose deletion was accepted and waits for its date. The number
 * and the PIN still work, up to ONE gate where the person keeps the account or lets it go; nobody is signed in before it,
 * and whoever has not given the PIN learns nothing. What the gate does is KeepAccount (tests/Feature/Accounts).
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
});

/** A patient whose account is switched off. */
function soffPatient(bool $twoStepOn = true, bool $consent = true): User
{
    $user = FlowsFixtures::patient($twoStepOn, $consent);
    DeletionFixtures::off(Person::query()->where('user_id', $user->id)->firstOrFail());

    return $user->refresh();
}

function soffTicket(User $user, bool $secondStep, array $more = []): string
{
    return app(IssueTicket::class)->handle(TicketKind::SecondStep, Surface::PatientApp, (string) $user->phone_hash, 'patient', $user->id,
        state: ['stage' => 'gates', 'second_step' => $secondStep] + $more)->ticket;
}

function soffDevice(): DeviceInfo
{
    return DeviceInfo::fromRequest(Request::create('/api/v1/auth/pin/verify', 'POST', [], [], [], ['HTTP_USER_AGENT' => 'Dorodi/1.0 Android']), Surface::PatientApp);
}

/** The code of the problem a step ends in, or 'passed'. */
function soffProblem(Closure $step): string
{
    try {
        $step();
    } catch (CodeProblem $problem) {
        return $problem->problemCode;
    } catch (AuthProblem $problem) {
        return $problem->problem;
    }

    return 'passed';
}

function soffNobodySignedIn(User $user): void
{
    test()->assertGuest();
    expect(DB::table('personal_access_tokens')->where('tokenable_id', $user->id)->count())->toBe(0)
        ->and(DB::table('device_sessions')->where('user_id', $user->id)->whereNull('ended_at')->count())->toBe(0);
}

it('stands the person at the gate after the code and the PIN, with a ticket and without a sign-in', function (): void {
    $user = soffPatient();

    FlowsFixtures::apiSignIn($user)->assertOk()
        ->assertJsonPath('next_step', 'gate')->assertJsonPath('gate', 'switched_off')
        ->assertJsonPath('token', null)->assertJson(fn ($json) => $json->whereType('ticket', 'string')->etc());
    soffNobodySignedIn($user);

    FlowsFixtures::webSignIn($user, 'app')->assertRedirect('/app/sign-in/gates/keep-account');
    soffNobodySignedIn($user);
    expect($user->refresh()->status)->toBe('closed');
});

it('answers everything before the PIN as for an account in use, a wrong PIN too', function (): void {
    $seen = [];
    foreach (['in use' => FlowsFixtures::patient(), 'switched off' => soffPatient()] as $kind => $user) {
        $code = FlowsFixtures::apiSignIn($user, pin: null);
        $wrong = $this->postJson('/api/v1/auth/pin/verify', ['ticket' => $code->json('ticket'), 'pin' => '730518']);
        $seen[$kind] = [$code->status(), collect($code->json())->except('ticket')->all(), $wrong->status(), $wrong->json()];
    }

    expect($seen['switched off'])->toBe($seen['in use'])
        ->and($seen['in use'][1]['next_step'])->toBe('second_step');
});

it('sends a person whose PIN must be reset to the reset first, as for an account in use', function (): void {
    $user = soffPatient();
    $user->forceFill(['pin_reset_required' => true])->save();

    FlowsFixtures::apiSignIn($user)->assertJsonPath('next_step', 'gate')->assertJsonPath('gate', 'pin_reset_required')->assertJsonPath('ticket', null);
});

it('asks the PIN also on a known device with two-step off: the gate never opens by the code alone', function (): void {
    $user = soffPatient(twoStepOn: false);
    $token = FlowsFixtures::trustedDevice($user, Surface::PatientApp->app());

    FlowsFixtures::apiSignIn($user, pin: null, trustToken: $token)->assertJsonPath('next_step', 'second_step');
});

it('sends a sign-in without the second step back to the start when the accept came in its middle', function (): void {
    $user = soffPatient(twoStepOn: false);
    $ticket = soffTicket($user, false, ['known_device' => true]);
    $flow = app(SignInFlow::class);

    expect(soffProblem(fn () => $flow->continueAfterGate(Surface::PatientApp, $ticket, soffDevice(), SignInStep::Code)))->toBe('ticket_invalid')
        ->and(soffProblem(fn () => $flow->atGate(Surface::PatientApp, $ticket, SignInStep::GateSwitchedOff)))->toBe('ticket_invalid');
    soffNobodySignedIn($user);
});

it('opens this gate before every other one, and only this one', function (): void {
    $user = soffPatient(consent: false);
    $ticket = soffTicket($user, true);
    $flow = app(SignInFlow::class);

    expect($flow->atGate(Surface::PatientApp, $ticket, SignInStep::GateSwitchedOff)->id)->toBe($user->id);
    foreach ([SignInStep::GateConsent, SignInStep::GateEnrol, SignInStep::GateSetPin, SignInStep::GatePinReset] as $other) {
        expect(soffProblem(fn () => $flow->atGate(Surface::PatientApp, $ticket, $other)))->toBe('ticket_invalid');
    }
});

it('does not open for an account in use', function (): void {
    $user = FlowsFixtures::patient();
    $ticket = soffTicket($user, true);

    expect(soffProblem(fn () => app(SignInFlow::class)->atGate(Surface::PatientApp, $ticket, SignInStep::GateSwitchedOff)))->toBe('ticket_invalid');
});

it('goes on to the next gate, or signs in, once the account was kept', function (bool $consent, SignInStep $next): void {
    $user = soffPatient(consent: $consent);
    $ticket = soffTicket($user, true);
    DataRightsRequest::query()->where('requested_by', $user->id)->where('status', 'switched_off')->firstOrFail()->forceFill(['status' => 'cancelled', 'closed_at' => now()])->save();
    $user->forceFill(['status' => 'active', 'closed_at' => null])->save();
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

    $result = app(SignInFlow::class)->continueAfterGate(Surface::PatientApp, $ticket, soffDevice(), SignInStep::GateSwitchedOff);

    expect($result->step)->toBe($next);
})->with(['consent current' => [true, SignInStep::SignedIn], 'consent due' => [false, SignInStep::GateConsent]]);

it('may follow the second step and nothing else in the table of steps', function (): void {
    $before = array_filter(SignInStep::cases(), fn (SignInStep $step): bool => $step->mayGoTo(SignInStep::GateSwitchedOff));

    expect(array_values($before))->toBe([SignInStep::SecondStep])
        ->and(SignInStep::GateSwitchedOff->isGate())->toBeTrue()
        ->and(SignInStep::GateSwitchedOff->mayGoTo(SignInStep::SignedIn))->toBeTrue();
});

it('resets the PIN while switched off, signs nobody in, and the new PIN leads to the gate', function (): void {
    $user = soffPatient();
    $phone = (string) $user->phone_enc;
    $this->postJson('/api/v1/auth/otp/request', ['phone' => $phone, 'purpose' => 'pin_reset'])->assertStatus(202);
    $ticket = $this->postJson('/api/v1/auth/otp/verify', ['phone' => $phone, 'code' => (string) FlowsFixtures::code($phone), 'purpose' => 'pin_reset'])
        ->assertOk()->json('ticket');

    $this->postJson('/api/v1/auth/pin/reset', ['ticket' => $ticket, 'pin' => '739164', 'pin_confirmation' => '739164'])->assertSuccessful();

    $user->refresh();
    expect(app(PinHasher::class)->check($user->id, '739164', $user->pin_hash))->toBeTrue()
        ->and($user->status)->toBe('closed')
        ->and($user->closed_at)->not->toBeNull();
    soffNobodySignedIn($user);
    $this->clock->advance('PT2M');
    FlowsFixtures::apiSignIn($user, pin: '739164')->assertJsonPath('gate', 'switched_off');
});

it('stays switched off through a lock and its unlock, and says locked in between', function (): void {
    $user = soffPatient();
    $closedAt = $user->closed_at?->getTimestamp();
    $admin = FactorsFixtures::user(['ADM']);

    app(LockAccount::class)->handle($admin, $user->id, 'Reported stolen phone');
    expect($user->refresh()->status)->toBe('locked')
        ->and($user->closed_at?->getTimestamp())->toBe($closedAt);
    FlowsFixtures::apiSignIn($user)->assertStatus(423)->assertJsonPath('code', 'account_locked');

    app(UnlockAccount::class)->handle($admin, $user->id, 'Owner verified at the desk');
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

    expect($user->refresh()->status)->toBe('closed')
        ->and($user->closed_at?->getTimestamp())->toBe($closedAt)
        ->and(UserTwoFactor::query()->where('user_id', $user->id)->exists())->toBeTrue();
    soffNobodySignedIn($user);
});
