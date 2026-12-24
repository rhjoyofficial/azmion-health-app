<?php

declare(strict_types=1);

use App\Core\Http\StaleWrite;
use App\Models\User;
use App\Modules\Accounts\Actions\FreezeFromLink;
use App\Modules\Doctors\Actions\Review\UnlockDoctorLogin;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Support\RecoveryPairRule;
use App\Modules\Foundation\Models\DeviceSession;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\PermissionKeys;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\AccessFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\RecoveryFixtures as Recovery;
use Tests\Support\ReviewFixtures;
use Tests\Support\ReviewPages;

/*
 * The way back from the link "this was not me" (plan-WP-11 decision 50): the old number of a doctor locks the login with it,
 * and an admin opens it again after a call-back. Whoever moved the number a short time ago is not the one who may.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->one = AccessFixtures::staff(['ADM'], 'Admin One');
    $this->two = AccessFixtures::staff(['ADM'], 'Admin Two');
    $this->doctor = Recovery::doctor();
});

/** The number is moved by this admin and the old number locks the login with its link. */
function wp11r4_frozen(User $by, Doctor $doctor, string $phone = '01922-222222'): void
{
    $old = (string) $doctor->user->refresh()->phone_enc;
    Recovery::change($by, $doctor, $phone);
    $texts = AccessFixtures::texts($old, 'security.phone_change_not_me');
    preg_match('#/freeze/([A-Za-z0-9_-]{43})#', (string) end($texts), $match);
    app(FreezeFromLink::class)->handle($match[1]);
    expect($doctor->user->refresh()->status)->toBe('locked');
}

function wp11r4_unlock(User $by, Doctor $doctor, ?string $version = null, string $reason = 'Called back, it was the doctor'): void
{
    AccessFixtures::signIn($by);
    app(UnlockDoctorLogin::class)->handle($by, $doctor->id, $reason, $version ?? RecoveryPairRule::lockVersion($doctor->id));
}

it('opens the login again and nothing else', function (): void {
    FlowsFixtures::trustedDevice($this->doctor->user);
    wp11r4_frozen($this->one, $this->doctor);
    $factors = Recovery::factors($this->doctor);
    $marks = Recovery::marks($this->doctor);

    wp11r4_unlock($this->two, $this->doctor);

    $user = $this->doctor->user->refresh();
    expect([$user->status, $user->phone_enc, $user->pin_reset_required])->toBe(['active', Recovery::NEW, false])
        ->and(Recovery::factors($this->doctor))->toBe($factors)
        ->and(Recovery::marks($this->doctor))->toBe($marks)
        ->and(DeviceSession::query()->where('user_id', $user->id)->whereNotNull('trust_token_hash')->count())->toBe(0)
        ->and(DB::table('auth_tickets')->where('user_id', $user->id)->whereNull('consumed_at')->where('kind', '<>', 'freeze')->count())->toBe(0);

    // The code and the PIN they always had, and never the code alone.
    auth()->logout();
    $this->flushSession();
    FlowsFixtures::webSignIn($user, 'console', pin: null)->assertRedirect('/console/sign-in/second-step');
    $this->post('/console/sign-in/second-step', ['pin' => FactorsFixtures::PIN])->assertRedirect('/console');
});

it('is written on the login and in the history of the doctor, with who and why', function (): void {
    wp11r4_frozen($this->one, $this->doctor);
    wp11r4_unlock($this->two, $this->doctor);

    foreach (['doctor.login_unlocked' => ['doctors', $this->doctor->id], 'account.unlocked' => ['users', $this->doctor->user_id]] as $action => $subject) {
        $rows = AccessFixtures::audits($action);
        expect($rows)->toHaveCount(1)
            ->and([$rows[0]->subject_type, $rows[0]->subject_id, $rows[0]->actor_user_id, $rows[0]->reason])->toBe([...$subject, $this->two->id, 'Called back, it was the doctor']);
    }
    $history = ReviewPages::open($this, "/admin/doctors/{$this->doctor->id}?tab=history", 'admin/doctors/show')['history']['audit']['data'];
    expect(array_column($history, 'action'))->toContain('doctor.login_unlocked');
});

it('is refused to the admin who moved the number, as long as one admin may not do both steps', function (): void {
    wp11r4_frozen($this->one, $this->doctor);
    $this->clock->advance('+24 hours')->advance('-1 second');
    $count = DB::table('audit_logs')->count();

    expect(ReviewFixtures::refusal(fn () => wp11r4_unlock($this->one, $this->doctor)))->toBe(['unlock_other_admin', 409])
        ->and($this->doctor->user->refresh()->status)->toBe('locked')
        ->and(DB::table('audit_logs')->count())->toBe($count);

    $this->clock->advance('+2 seconds');
    wp11r4_unlock($this->one, $this->doctor);
    expect($this->doctor->user->refresh()->status)->toBe('active');
});

it('follows the setting of the window, and never less than a day', function (int $hours, string $later): void {
    ReviewFixtures::setting('doctors.account_recovery.second_admin_hours', $hours);
    wp11r4_frozen($this->one, $this->doctor);
    $this->clock->advance($later);

    expect(ReviewFixtures::refusal(fn () => wp11r4_unlock($this->one, $this->doctor)))->toBe(['unlock_other_admin', 409]);
})->with([[48, '+47 hours'], [1, '+23 hours']]);

it('asks for the key of the unlock, a fresh second step and a reason, and is never for oneself', function (): void {
    wp11r4_frozen($this->one, $this->doctor);
    foreach (['OPS', 'ML', 'FIN'] as $role) {
        expect(fn () => wp11r4_unlock(AccessFixtures::staff([$role], $role), $this->doctor))->toThrow(AuthorizationException::class);
    }
    $version = RecoveryPairRule::lockVersion($this->doctor->id);
    AccessFixtures::signIn($this->two, stepUp: false);
    expect(fn () => app(UnlockDoctorLogin::class)->handle($this->two, $this->doctor->id, 'x', $version))->toThrow(AuthProblem::class)
        ->and(ReviewFixtures::refusal(fn () => wp11r4_unlock($this->two, $this->doctor, reason: ' ')))->toBe(['reason_missing', 422]);
    ReviewPages::samePerson($this->two, $this->doctor);
    expect(ReviewFixtures::refusal(fn () => wp11r4_unlock($this->two, $this->doctor)))->toBe(['own_record', 403]);

    // The Gate still says yes from its memory; the tables say that the role is gone.
    $three = AccessFixtures::staff(['ADM'], 'Admin Three');
    FactorsFixtures::permissions(PermissionKeys::all());
    DB::table('user_roles')->where('user_id', $three->id)->update(['revoked_at' => '2027-01-15 05:00:00+00']);
    expect(fn () => wp11r4_unlock($three, $this->doctor))->toThrow(AuthorizationException::class)
        ->and($this->doctor->user->refresh()->status)->toBe('locked');
});

it('refuses a login that is not locked, a page from before the newest lock, and an erased application', function (): void {
    expect(ReviewFixtures::refusal(fn () => wp11r4_unlock($this->two, $this->doctor)))->toBe(['login_not_locked', 409]);

    wp11r4_frozen($this->one, $this->doctor);
    $seen = RecoveryPairRule::lockVersion($this->doctor->id);
    wp11r4_unlock($this->two, $this->doctor, $seen);
    // The second click, and then a new lock that this page never showed.
    expect(ReviewFixtures::refusal(fn () => wp11r4_unlock($this->two, $this->doctor, $seen)))->toBe(['login_not_locked', 409]);
    $this->clock->advance('+1 hour');
    wp11r4_frozen($this->one, $this->doctor, '01833-333333');
    expect(fn () => wp11r4_unlock($this->two, $this->doctor, $seen))->toThrow(StaleWrite::class)
        ->and(fn () => wp11r4_unlock($this->two, $this->doctor, ''))->toThrow(StaleWrite::class)
        ->and($this->doctor->user->refresh()->status)->toBe('locked');

    $erased = ReviewFixtures::application('rejected');
    DB::table('doctors')->where('id', $erased->id)->update(['erased_at' => '2027-01-14 06:00:00+00']);
    expect(fn () => wp11r4_unlock($this->two, $erased, 'W/"x"'))->toThrow(ModelNotFoundException::class);
});

it('works for an applicant, and gives a login that waits for its end back to that wait', function (): void {
    $applicant = ReviewFixtures::application('draft');
    Recovery::number($applicant->user, '+8801744444444');
    wp11r4_frozen($this->one, $applicant);
    wp11r4_unlock($this->two, $applicant);
    expect($applicant->user->refresh()->status)->toBe('active');

    DB::table('users')->where('id', $this->doctor->user_id)->update(['status' => 'locked', 'closed_at' => '2027-01-14 06:00:00+00']);
    wp11r4_unlock($this->two, $this->doctor);
    expect($this->doctor->user->refresh()->status)->toBe('closed');
});

describe('the page', function (): void {
    beforeEach(function (): void {
        $this->url = "/admin/doctors/{$this->doctor->id}";
        $this->card = fn (): ?array => ReviewPages::open($this, $this->url, 'admin/doctors/show')['account'];
    });

    it('says that the login is locked and since when, and offers the unlock to the key alone', function (): void {
        AccessFixtures::signIn($this->two);
        expect(($this->card)()['lock'])->toBeNull();

        wp11r4_frozen($this->one, $this->doctor);
        $this->clock->advance('+1 hour');
        AccessFixtures::signIn($this->two);
        expect(($this->card)()['lock'])->toBe([
            'since' => '2027-01-15T06:00:00Z',
            'version' => RecoveryPairRule::lockVersion($this->doctor->id),
            'unlock' => ['url' => url("{$this->url}/unlock"), 'stepUp' => true],
        ]);

        AccessFixtures::actor(['FIN']);
        FactorsFixtures::permissions([PermissionKeys::ROLES_MANAGE]);
        $lock = ($this->card)()['lock'];
        expect([$lock['since'], $lock['unlock']])->toBe(['2027-01-15T06:00:00Z', null]);
    });

    it('is unlocked from the card with one line that says so, and refused in words of its own', function (): void {
        wp11r4_frozen($this->one, $this->doctor);
        AccessFixtures::signIn($this->one);
        $lock = ($this->card)()['lock'];
        ReviewPages::send($this, 'POST', $lock['unlock']['url'], ['reason' => 'Called back', 'version' => $lock['version']])->assertStatus(303)->assertSessionHasErrors(['form']);
        expect(session('errors')->first('form'))->not->toMatch('/^[a-z_.]+$/');

        AccessFixtures::signIn($this->two);
        ReviewPages::send($this, 'POST', $lock['unlock']['url'], ['reason' => ' ', 'version' => $lock['version']])->assertStatus(303)->assertSessionHasErrors(['reason']);
        ReviewPages::send($this, 'POST', $lock['unlock']['url'], ['reason' => 'Called back', 'version' => $lock['version']])
            ->assertStatus(303)->assertSessionHasNoErrors()->assertRedirect($this->url)->assertSessionHas('inertia.flash_data.toast');
        expect($this->doctor->user->refresh()->status)->toBe('active')
            ->and(($this->card)()['lock'])->toBeNull()
            ->and(json_encode(session()->all(), JSON_THROW_ON_ERROR))->not->toContain('doctors_admin.');
    });

    it('has a route with the key, the PIN and the limit, closed to a doctor, to a guest and to a word that is no id', function (): void {
        $route = Route::getRoutes()->getByName('admin.doctors.unlock');
        expect($route?->uri())->toBe('admin/doctors/{doctor}/unlock')
            ->and($route->methods())->toBe(['POST'])
            ->and($route->gatherMiddleware())->toContain('auth', 'device-session', 'surface:admin', 'idle', 'auth-page', 'can:foundation.users.unlock', 'step_up', 'throttle:api');

        AccessFixtures::actor(['OPS']);
        $this->postJson("{$this->url}/unlock")->assertForbidden();
        AccessFixtures::actor(['ADM'], stepUp: false);
        expect((string) $this->postJson("{$this->url}/unlock")->getContent())->toContain('step_up_required');
        AccessFixtures::signIn($this->two);
        $this->postJson('/admin/doctors/not-an-id/unlock')->assertNotFound();
        AccessFixtures::signIn($this->doctor->user);
        $this->postJson("{$this->url}/unlock")->assertForbidden()->assertJsonPath('code', 'wrong_surface');
        auth()->logout();
        $this->flushSession();
        $this->postJson("{$this->url}/unlock")->assertUnauthorized();
    });
});
