<?php

declare(strict_types=1);

use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Time\TestClock;
use App\Modules\Foundation\Actions\DisableTwoStep;
use App\Modules\Foundation\Actions\EnableTwoStep;
use App\Modules\Foundation\Actions\ResetSecondStep;
use App\Modules\Foundation\Models\DeviceSession;
use App\Modules\Foundation\Models\StaffApproval;
use App\Modules\Foundation\Models\UserTwoFactor;
use App\Modules\Foundation\Support\SecondAdminApproval;
use App\Modules\Foundation\Support\StaffApprovals;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\FactorsFixtures;

/*
 * Two-step on and off (CR-05; plan-WP-07 decisions 16, 17, 18; R7, R11, R17) and the admin reset of a lost second
 * step. The deferred backstop fires with SET CONSTRAINTS ALL IMMEDIATE (RefreshDatabase never commits, CLAUDE.md).
 */

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    FactorsFixtures::boot();
});

function twoStepOn(string $userId): bool
{
    return (bool) UserTwoFactor::query()->where('user_id', $userId)->value('enabled');
}

it('lets a patient turn two-step off with a fresh step-up and the PIN: when, why, event, audit', function (): void {
    $user = FactorsFixtures::user(['PAT']);
    FactorsFixtures::actWithStepUp($user);

    app(DisableTwoStep::class)->handle($user, pin: FactorsFixtures::PIN);
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

    $twoFactor = UserTwoFactor::query()->where('user_id', $user->id)->sole();
    expect($twoFactor->enabled)->toBeFalse()
        ->and($twoFactor->disabled_reason)->toBe('user')
        ->and($twoFactor->disabled_at?->toIso8601ZuluString())->toBe('2027-01-15T06:00:00Z')
        ->and(FactorsFixtures::events($user))->toBe(['pin_ok', 'two_step_off'])
        ->and(FactorsFixtures::audits($twoFactor->id))->toContain('two_factor.disabled');
});

it('lets a doctor with DOC and DUT turn it off', function (): void {
    $user = FactorsFixtures::user(['DOC', 'DUT']);
    FactorsFixtures::actWithStepUp($user);

    app(DisableTwoStep::class)->handle($user, pin: FactorsFixtures::PIN);
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

    expect(twoStepOn($user->id))->toBeFalse();
});

it('refuses with 403 two_step_required_by_role when any active role is off the list, before asking anything', function (array $roles): void {
    $user = FactorsFixtures::user($roles);
    FactorsFixtures::actWithStepUp($user);

    $problem = FactorsFixtures::problem(fn () => app(DisableTwoStep::class)->handle($user, pin: FactorsFixtures::PIN));

    expect($problem?->problem)->toBe('two_step_required_by_role')->and($problem?->status)->toBe(403)
        ->and(twoStepOn($user->id))->toBeTrue()
        ->and(FactorsFixtures::events($user))->toBe([]);
})->with([
    'staff' => [['OPS']],
    'admin' => [['ADM']],
    'doctor who is also a supervisor' => [['DOC', 'SUP']],
    'caregiver (O1)' => [['CG']],
    'partner user' => [['PU']],
]);

it('refuses a user with no active role (R17)', function (): void {
    $user = FactorsFixtures::user(['PAT']);
    DB::table('user_roles')->where('user_id', $user->id)->update(['revoked_at' => '2027-01-14 06:00:00+00']);
    FactorsFixtures::actWithStepUp($user);

    expect(FactorsFixtures::problem(fn () => app(DisableTwoStep::class)->handle($user, pin: FactorsFixtures::PIN))?->problem)
        ->toBe('two_step_required_by_role');
});

it('follows a narrowed admin list: DOC may not once the list is PAT and FAD', function (): void {
    app(SettingsService::class)->asSystem()->set('two_step.roles_may_disable', ['PAT', 'FAD'], SettingScope::global(), 'Doctors keep two-step');
    $doctor = FactorsFixtures::user(['DOC']);
    FactorsFixtures::actWithStepUp($doctor);

    expect(FactorsFixtures::problem(fn () => app(DisableTwoStep::class)->handle($doctor, pin: FactorsFixtures::PIN))?->problem)
        ->toBe('two_step_required_by_role');
});

it('needs a fresh step-up (403 step_up_required) and then the current second step', function (): void {
    $user = FactorsFixtures::user(['PAT']);
    $this->actingAs($user);
    FactorsFixtures::device($user, CarbonImmutable::now()->subMinutes(10));

    expect(FactorsFixtures::problem(fn () => app(DisableTwoStep::class)->handle($user, pin: FactorsFixtures::PIN))?->problem)->toBe('step_up_required');

    FactorsFixtures::device($user, CarbonImmutable::now());
    expect(FactorsFixtures::problem(fn () => app(DisableTwoStep::class)->handle($user, pin: '000999'))?->problem)->toBe('pin_invalid')
        ->and(twoStepOn($user->id))->toBeTrue()
        ->and(FactorsFixtures::events($user))->toBe(['pin_failed']);
});

it('turns two-step back on with the PIN: event, audit; already on changes nothing', function (): void {
    $user = FactorsFixtures::user(['PAT'], twoStepOn: false);
    $this->clock->advance('1 second');

    app(EnableTwoStep::class)->handle($user, FactorsFixtures::PIN);
    app(EnableTwoStep::class)->handle($user, FactorsFixtures::PIN);

    $twoFactor = UserTwoFactor::query()->where('user_id', $user->id)->sole();
    expect($twoFactor->enabled)->toBeTrue()->and($twoFactor->disabled_at)->toBeNull()
        ->and(FactorsFixtures::events($user, 'two_step_on'))->toHaveCount(1)
        ->and(array_count_values(FactorsFixtures::audits($twoFactor->id))['two_factor.enabled'])->toBe(1);
});

it('refuses to turn it on with a wrong PIN', function (): void {
    $user = FactorsFixtures::user(['PAT'], twoStepOn: false);

    expect(FactorsFixtures::problem(fn () => app(EnableTwoStep::class)->handle($user, '000999'))?->problem)->toBe('pin_invalid')
        ->and(twoStepOn($user->id))->toBeFalse();
});

it('lets an admin reset a doctor second step: PIN and secret cleared, a 24-hour window, all devices out, audited', function (): void {
    $admin = FactorsFixtures::user(['ADM']);
    $doctor = FactorsFixtures::user(['DOC'], method: 'totp');
    $device = DeviceSession::factory()->create(['user_id' => $doctor->id, 'app' => 'doctor_app']);
    $token = $doctor->createToken('doctor-app', ['app:doctor']);
    DB::table('personal_access_tokens')->where('id', $token->accessToken->getKey())->update(['device_session_id' => $device->id]);
    $this->actingAs($admin);

    app(ResetSecondStep::class)->handle($admin, $doctor, 'Lost phone, called from the clinic number');

    $twoFactor = UserTwoFactor::query()->where('user_id', $doctor->id)->sole();
    expect($doctor->refresh()->pin_hash)->toBeNull()
        ->and($twoFactor->method)->toBe('pin')
        ->and($twoFactor->secret_enc)->toBeNull()
        ->and($twoFactor->recovery_codes_enc)->toBeNull()
        ->and($twoFactor->enabled)->toBeTrue()
        ->and($twoFactor->enrol_until?->toIso8601ZuluString())->toBe('2027-01-16T06:00:00Z')
        ->and($twoFactor->enrol_opened_by)->toBe($admin->id)
        ->and($device->refresh()->revoked_at)->not->toBeNull()
        ->and($device->revoked_by)->toBe($admin->id)
        ->and(DB::table('personal_access_tokens')->where('device_session_id', $device->id)->count())->toBe(0)
        ->and(FactorsFixtures::events($doctor))->toContain('pin_reset')
        ->and(DB::table('audit_logs')->where('subject_id', $twoFactor->id)->where('action', 'two_factor.reset_by_admin')->value('reason'))
        ->toBe('Lost phone, called from the clinic number');
});

it('refuses the reset by a non-admin, on oneself, on a patient, and without a reason', function (Closure $call, string $exception): void {
    $admin = FactorsFixtures::user(['ADM']);
    $ops = FactorsFixtures::user(['OPS']);
    $patient = FactorsFixtures::user(['PAT']);

    expect(fn () => $call($admin, $ops, $patient))->toThrow($exception);
})->with([
    'not an admin' => [fn ($admin, $ops) => app(ResetSecondStep::class)->handle($ops, $admin, 'x'), AuthorizationException::class],
    'oneself' => [fn ($admin) => app(ResetSecondStep::class)->handle($admin, $admin, 'x'), AuthorizationException::class],
    'a patient' => [fn ($admin, $ops, $patient) => app(ResetSecondStep::class)->handle($admin, $patient, 'x'), AuthorizationException::class],
    'no reason' => [fn ($admin, $ops) => app(ResetSecondStep::class)->handle($admin, $ops, '  '), ValidationException::class],
]);

it('needs a second admin to approve the reset of an admin', function (): void {
    $first = FactorsFixtures::user(['ADM']);
    $second = FactorsFixtures::user(['ADM']);
    $target = FactorsFixtures::user(['ADM']);
    $ops = FactorsFixtures::user(['OPS']);

    // FIX-1: the consent of a second admin to a pending request of the first (a made-up approver id is no consent).
    $approval = new StaffApproval;
    $approval->forceFill(['action' => StaffApproval::SECOND_STEP_RESET, 'target_user_id' => $target->id, 'requested_by' => $first->id,
        'payload_hash' => StaffApprovals::resetPayload($target->id), 'reason' => 'Lost phone', 'status' => 'pending',
        'expires_at' => CarbonImmutable::now()->addHour(), 'created_at' => CarbonImmutable::now(), 'updated_at' => CarbonImmutable::now()])->save();
    $consent = fn ($approver) => new SecondAdminApproval($approval->id, $approver, StaffApproval::SECOND_STEP_RESET);

    expect(fn () => app(ResetSecondStep::class)->handle($first, $target, 'Lost phone'))->toThrow(AuthorizationException::class)
        ->and(fn () => app(ResetSecondStep::class)->handle($first, $target, 'Lost phone', $consent($first)))->toThrow(AuthorizationException::class)
        ->and(fn () => app(ResetSecondStep::class)->handle($first, $target, 'Lost phone', $consent($ops)))->toThrow(AuthorizationException::class);

    app(ResetSecondStep::class)->handle($first, $target, 'Lost phone', $consent($second));
    expect($target->refresh()->pin_hash)->toBeNull();
});
