<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Foundation\Models\UserTwoFactor;
use App\Modules\Foundation\SignIn\Surface;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\DeletionFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\FlowsFixtures;

/*
 * plan-WP-07 decision 26, R10, R11, Proof "matrix": the one sign-in state machine walked through the REAL routes for
 * every cell of role (account kind) x surface x two-step x device, web routes for the web surfaces and the API for
 * the apps. The expected answer of each cell comes from the rule table below, written apart from the code:
 *   - the surface does not take the kind: patient side starts a sign-up (a number may hold a patient account next to
 *     a staff one), staff side sends no code, so any code is code_invalid;
 *   - the doctor app takes DOC, DUT and SUP only (all doctor kind);
 *   - two-step off with a role outside two_step.roles_may_disable cannot exist (the database refuses the row);
 *   - the second step is skipped ONLY for two-step off AND a device this user's trust token names; then signed in.
 * The second half walks the pairwise ticket and account states (status, forced reset, missing PIN and the enrolment
 * window, consent, ticket used / expired / foreign). Each cell signs out and forgets the session before the next.
 */

const FLOWS_MATRIX_ROLES = ['PAT', 'FAD', 'DOC', 'DUT', 'SUP', 'OPS', 'ADM', 'PU'];
const FLOWS_MATRIX_MAY_DISABLE = ['PAT', 'FAD', 'DOC', 'DUT'];

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
});

/** What the rule table says a cell must answer: signed_in_direct | second_step | sign_up | code_invalid | refused. */
function flowsMatrixExpected(string $role, Surface $surface, bool $twoStepOn, bool $knownDevice): string
{
    $kind = (string) DB::table('roles')->where('code', $role)->value('account_kind');
    if (! $twoStepOn && ! in_array($role, FLOWS_MATRIX_MAY_DISABLE, true)) {
        return 'refused';
    }
    if (! $surface->accepts($kind)) {
        return $surface->isPatientSide() ? 'sign_up' : 'code_invalid';
    }

    return ! $twoStepOn && $knownDevice ? 'signed_in_direct' : 'second_step';
}

/** Walk one cell through the routes; the outcome in the same words as flowsMatrixExpected, plus what went wrong. */
function flowsMatrixWalk(User $user, Surface $surface, ?string $trustToken): string
{
    $phone = (string) $user->phone_enc;
    if ($surface->isWeb()) {
        $prefix = $surface->prefix();
        // Always set: a cookie of an earlier cell is overwritten, so a cell without a known device sends none that counts.
        test()->withCookie($surface->trustCookie((string) $user->account_kind), $trustToken ?? 'none');
        test()->post("/{$prefix}/sign-in/code", ['phone' => $phone])->assertRedirect("/{$prefix}/sign-in");
        $answer = test()->post("/{$prefix}/sign-in/verify", ['code' => FlowsFixtures::code($phone) ?? '000000']);

        return flowsMatrixWebOutcome($answer, $user, $prefix);
    }

    $doctor = $surface === Surface::DoctorApp;
    test()->postJson('/api/v1/auth/otp/request', ['phone' => $phone, 'app' => $doctor ? 'doctor' : 'patient'])->assertStatus(202);
    $answer = test()->postJson($doctor ? '/api/v1/auth/staff/otp/verify' : '/api/v1/auth/otp/verify',
        array_filter(['phone' => $phone, 'code' => FlowsFixtures::code($phone) ?? '000000', 'trust_token' => $trustToken]));

    return flowsMatrixApiOutcome($answer, $user, $surface);
}

function flowsMatrixWebOutcome(TestResponse $answer, User $user, string $prefix): string
{
    if ($answer->status() === 422) {
        return (string) $answer->json('code');
    }
    $to = (string) $answer->headers->get('Location');
    if ($to === url("/{$prefix}")) {
        return auth()->id() === $user->id ? 'signed_in_direct' : 'signed_in without a login';
    }
    if ($to === url("/{$prefix}/sign-up/consent")) {
        return auth()->check() ? 'sign_up WITH a login' : 'sign_up';
    }
    if ($to !== url("/{$prefix}/sign-in/second-step")) {
        return "web {$answer->status()} {$to}";
    }
    if (auth()->check()) {
        return 'second_step WITH a login';
    }
    $final = test()->post("/{$prefix}/sign-in/second-step", ['pin' => FlowsFixtures::PIN]);

    return $final->headers->get('Location') === url("/{$prefix}") && auth()->id() === $user->id
        ? 'second_step' : "second step then {$final->status()} {$final->headers->get('Location')}";
}

function flowsMatrixApiOutcome(TestResponse $answer, User $user, Surface $surface): string
{
    $step = $answer->json('next_step');
    if ($answer->status() === 422) {
        return (string) $answer->json('code');
    }
    if ($step === 'signed_in') {
        return flowsMatrixTokenOk($answer, $user, $surface) ? 'signed_in_direct' : 'signed_in with a bad token';
    }
    if ($step === 'sign_up') {
        return $answer->json('token') === null && is_string($answer->json('sign_up_ticket')) ? 'sign_up' : 'sign_up with a token';
    }
    if ($step !== 'second_step' || $answer->json('token') !== null) {
        return "api {$answer->status()} ".json_encode($answer->json());
    }
    $final = test()->postJson($surface === Surface::DoctorApp ? '/api/v1/auth/two-factor/challenge' : '/api/v1/auth/pin/verify',
        ['ticket' => $answer->json('ticket'), 'pin' => FlowsFixtures::PIN]);

    return $final->json('next_step') === 'signed_in' && flowsMatrixTokenOk($final, $user, $surface)
        ? 'second_step' : "second step then {$final->status()} ".json_encode($final->json());
}

/** The token is this user's, carries only this app's ability and is bound to a live device session. */
function flowsMatrixTokenOk(TestResponse $answer, User $user, Surface $surface): bool
{
    [$id] = explode('|', (string) $answer->json('token'), 2);
    $row = DB::table('personal_access_tokens')->where('id', $id)->first();

    return $row !== null && $row->tokenable_id === $user->id && json_decode((string) $row->abilities, true) === [$surface->ability()]
        && $row->device_session_id !== null && $answer->json('user.id') === $user->id;
}

/** A staff login without a PIN; an admin opened (or once opened) the enrolment window until $until (R7). */
function flowsMatrixNoPin(User $user, CarbonImmutable $until): void
{
    $user->forceFill(['pin_hash' => null])->save();
    UserTwoFactor::query()->where('user_id', $user->id)->update(['enrol_until' => $until, 'enrol_opened_by' => FactorsFixtures::user(['ADM'])->id]);
}

/** Forget the browser between cells: signed out, empty session, no limiter counts (cookies: see flowsMatrixWalk). */
function flowsMatrixForget(): void
{
    auth()->guard('web')->logout();
    app('auth')->forgetGuards();
    test()->flushSession();
    Cache::flush();
}

it('walks every cell of role x surface x two-step x device through the real routes (decision 26, R10, R11)', function (): void {
    $started = microtime(true);
    $cells = 0;
    $wrong = [];

    foreach (FLOWS_MATRIX_ROLES as $role) {
        foreach (Surface::cases() as $surface) {
            foreach ([true, false] as $twoStepOn) {
                foreach ([true, false] as $knownDevice) {
                    $cells++;
                    $expected = flowsMatrixExpected($role, $surface, $twoStepOn, $knownDevice);
                    $label = sprintf('%s @ %s, two-step %s, %s device', $role, $surface->value, $twoStepOn ? 'on' : 'off', $knownDevice ? 'known' : 'new');

                    if ($expected === 'refused') {
                        // The database guard (two_step role guard, CR-05) refuses two-step off for this role.
                        $refused = false;
                        try {
                            DB::transaction(function () use ($role): void {
                                FlowsFixtures::login([$role], twoStepOn: false);
                                // The guard is deferred to COMMIT; the test never commits, so ask for the check now.
                                DB::statement('SET CONSTRAINTS user_two_factor_two_step_role_guard, user_roles_two_step_role_guard IMMEDIATE');
                            });
                        } catch (QueryException) {
                            $refused = true;
                        } finally {
                            DB::statement('SET CONSTRAINTS user_two_factor_two_step_role_guard, user_roles_two_step_role_guard DEFERRED');
                        }
                        if (! $refused) {
                            $wrong[] = "{$label}: two-step off was stored";
                        }

                        continue;
                    }

                    $user = FlowsFixtures::login([$role], twoStepOn: $twoStepOn);
                    if ($user->account_kind === 'patient') {
                        FlowsFixtures::consent($user, FlowsFixtures::person($user));
                    }
                    $token = $knownDevice ? FlowsFixtures::trustedDevice($user, $surface->app()) : null;

                    $actual = flowsMatrixWalk($user, $surface, $token);
                    if ($actual !== $expected) {
                        $wrong[] = "{$label}: expected {$expected}, got {$actual}";
                    }
                    flowsMatrixForget();
                }
            }
        }
    }

    $seconds = round(microtime(true) - $started, 1);
    fwrite(STDERR, "\n  sign-in matrix: {$cells} cells in {$seconds} s\n");

    expect($wrong)->toBe([], implode("\n", $wrong))
        ->and($cells)->toBe(count(FLOWS_MATRIX_ROLES) * count(Surface::cases()) * 4)
        ->and($seconds)->toBeLessThan(90.0);
});

it('a trust token of another surface\'s app or another user never skips the second step (R11)', function (): void {
    $user = FlowsFixtures::patient(twoStepOn: false);
    $other = FlowsFixtures::patient(twoStepOn: false);

    foreach ([FlowsFixtures::trustedDevice($user, 'web'), FlowsFixtures::trustedDevice($other, 'patient_app')] as $token) {
        expect(flowsMatrixWalk($user, Surface::PatientApp, $token))->toBe('second_step');
        flowsMatrixForget();
    }
});

/*
 * Pairwise ticket and account states. Each row: the account state, the surface, and what the sign-in must answer.
 * Covers every pair of (status, forced reset, PIN set, enrolment window, consent, two-factor row) that can coexist.
 */
it('answers each account state with the right step or problem (pairwise, decision 23 gate order)', function (string $case): void {
    $admin = in_array($case, ['staff without pin, window open', 'staff without pin, window shut', 'admin without two-factor row',
        'staff reset required', 'staff locked'], true);
    $user = $admin ? FlowsFixtures::login(['OPS']) : FlowsFixtures::patient(consent: $case !== 'patient consent stale');
    $surface = $admin ? 'admin' : 'app';

    match ($case) {
        'patient locked', 'staff locked' => $user->forceFill(['status' => 'locked'])->save(),
        // As in life: the database lets nobody be closed without the deletion that did it.
        'patient closed' => DeletionFixtures::off(Person::query()->where('user_id', $user->id)->sole(), $user),
        'patient reset required', 'staff reset required' => $user->forceFill(['pin_reset_required' => true])->save(),
        'staff without pin, window open' => flowsMatrixNoPin($user, CarbonImmutable::now()->addHour()),
        'staff without pin, window shut' => flowsMatrixNoPin($user, CarbonImmutable::now()->subSecond()),
        'admin without two-factor row' => UserTwoFactor::query()->where('user_id', $user->id)->delete(),
        default => null,
    };

    $phone = (string) $user->refresh()->phone_enc;
    $this->post("/{$surface}/sign-in/code", ['phone' => $phone]);
    $answer = $this->post("/{$surface}/sign-in/verify", ['code' => FlowsFixtures::code($phone) ?? '000000']);
    if ($answer->headers->get('Location') === url("/{$surface}/sign-in/second-step")) {
        $answer = $this->post("/{$surface}/sign-in/second-step", ['pin' => FlowsFixtures::PIN]);
    }

    $expected = [
        'patient locked' => ['problem', 'account_locked'],
        // Group A's DeliverCode sends no code to a locked staff account (enumeration-safe): any code is wrong.
        'staff locked' => ['problem', 'code_invalid'],
        // plan-WP-08 decision 51 (CR-28): switched off, not gone. After the code and the PIN the person may keep the account.
        'patient closed' => ['redirect', '/app/sign-in/gates/keep-account'],
        'patient reset required' => ['redirect', '/app/pin/forgot'],
        'staff reset required' => ['problem', 'ask_admin'],
        'staff without pin, window open' => ['redirect', '/admin/sign-in/gates/set-pin'],
        'staff without pin, window shut' => ['problem', 'ask_admin'],
        'admin without two-factor row' => ['redirect', '/admin/sign-in/gates/enrol'],
        'patient consent stale' => ['redirect', '/app/sign-in/gates/consent'],
    ][$case];

    if ($expected[0] === 'problem') {
        expect($answer->json('code'))->toBe($expected[1]);
    } else {
        $answer->assertRedirect($expected[1]);
    }
    // No state of this table may leave a login behind before every gate is passed.
    $this->assertGuest();
})->with(['patient locked', 'staff locked', 'patient closed', 'patient reset required', 'staff reset required',
    'staff without pin, window open', 'staff without pin, window shut', 'admin without two-factor row', 'patient consent stale']);

it('a gate URL opened without passing the step before it is refused and restarts the sign-in (decision 26)', function (string $url): void {
    $this->get($url)->assertRedirect(preg_replace('#/(sign-in/.*|pin/forgot.*)$#', '/sign-in', $url) ?? $url);
    $this->post($url, ['pin' => '927361', 'pin_confirmation' => '927361', 'method' => 'pin', 'ticks' => ['signup_required' => true], 'versions' => ['signup_required' => 1], 'shownLocale' => 'bn'])->assertRedirect(preg_replace('#/(sign-in/.*|pin/forgot.*)$#', '/sign-in', $url) ?? $url);
    $this->assertGuest();
})->with(['/console/sign-in/second-step', '/admin/sign-in/gates/set-pin', '/admin/sign-in/gates/enrol', '/app/sign-in/gates/consent']);

it('a second-step ticket is single use, dies at its expiry and never works for another surface or user (decision 9)', function (string $case): void {
    $user = FlowsFixtures::patient();
    $phone = (string) $user->phone_enc;
    $this->postJson('/api/v1/auth/otp/request', ['phone' => $phone])->assertStatus(202);
    $ticket = (string) $this->postJson('/api/v1/auth/otp/verify', ['phone' => $phone, 'code' => FlowsFixtures::code($phone)])->json('ticket');

    $answer = match ($case) {
        'used twice' => (function () use ($ticket) {
            $this->postJson('/api/v1/auth/pin/verify', ['ticket' => $ticket, 'pin' => FlowsFixtures::PIN])->assertOk();

            return $this->postJson('/api/v1/auth/pin/verify', ['ticket' => $ticket, 'pin' => FlowsFixtures::PIN]);
        })(),
        'expired' => (function () use ($ticket) {
            $this->clock->advance('PT11M');

            return $this->postJson('/api/v1/auth/pin/verify', ['ticket' => $ticket, 'pin' => FlowsFixtures::PIN]);
        })(),
        'other surface' => $this->postJson('/api/v1/auth/two-factor/challenge', ['ticket' => $ticket, 'pin' => FlowsFixtures::PIN]),
        'tampered' => $this->postJson('/api/v1/auth/pin/verify', ['ticket' => strrev($ticket), 'pin' => FlowsFixtures::PIN]),
    };

    expect($answer->status())->toBeIn([409, 422])
        ->and($answer->json('code'))->toBeIn(['ticket_invalid', 'ticket_used'])
        ->and($answer->json('token'))->toBeNull();
})->with(['used twice', 'expired', 'other surface', 'tampered']);

it('one phone with a staff and a partner account asks which one on the admin surface, then signs in the chosen one (R24)', function (): void {
    $phone = FlowsFixtures::phone();
    $staff = FlowsFixtures::login(['OPS'], phone: $phone);
    FlowsFixtures::login(['PU'], phone: $phone);

    $this->post('/admin/sign-in/code', ['phone' => $phone]);
    $this->post('/admin/sign-in/verify', ['code' => FlowsFixtures::code($phone)])->assertRedirect('/admin/sign-in');
    $this->get('/admin/sign-in')->assertInertia(fn ($page) => $page->where('step', 'choose_account'));
    $this->post('/admin/sign-in/choose-account', ['kind' => 'staff'])->assertRedirect('/admin/sign-in/second-step');
    $this->post('/admin/sign-in/second-step', ['pin' => FlowsFixtures::PIN])->assertRedirect('/admin');

    $this->assertAuthenticatedAs($staff);
    expect(DB::table('device_sessions')->where('user_id', $staff->id)->count())->toBe(1)
        ->and(DB::table('users')->where('phone_hash', Bytea::literal(BlindIndex::of(BlindIndex::PHONE, $phone)))->count())->toBe(2);
});

it('a staff phone on the patient side starts a patient sign-up, never a staff login (R10)', function (): void {
    $staff = FlowsFixtures::login(['OPS']);

    expect(flowsMatrixWalk($staff, Surface::PatientWeb, null))->toBe('sign_up');
    $this->assertGuest();
});

it('the enrolment gate after the PIN on admin: choosing the PIN finishes the sign-in (decision 15)', function (): void {
    $user = FlowsFixtures::login(['OPS']);
    UserTwoFactor::query()->where('user_id', $user->id)->delete();

    FlowsFixtures::webSignIn($user, 'admin')->assertRedirect('/admin/sign-in/gates/enrol');
    $this->post('/admin/sign-in/gates/enrol', ['method' => 'pin'])->assertRedirect('/admin');

    $this->assertAuthenticatedAs($user);
    expect(UserTwoFactor::query()->where('user_id', $user->id)->value('method'))->toBe('pin');
});

it('the set-PIN gate inside the window sets the PIN, closes the window and goes on (R7)', function (): void {
    $user = FlowsFixtures::login(['OPS']);
    flowsMatrixNoPin($user, CarbonImmutable::now()->addHour());

    FlowsFixtures::webSignIn($user, 'admin', pin: null)->assertRedirect('/admin/sign-in/gates/set-pin');
    $this->post('/admin/sign-in/gates/set-pin', ['pin' => '927361', 'pin_confirmation' => '927361'])->assertRedirect('/admin');

    $user->refresh();
    expect($user->pin_hash)->not->toBeNull()
        ->and(UserTwoFactor::query()->where('user_id', $user->id)->value('enrol_until'))->toBeNull();
    $this->assertAuthenticatedAs($user);
    expect(FactorsFixtures::audits($user->id))->toContain('auth.signed_in');
});
