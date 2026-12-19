<?php

declare(strict_types=1);

use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Time\TestClock;
use App\Modules\Foundation\Actions\GrantRole;
use App\Modules\Foundation\Actions\RevokeRole;
use App\Modules\Foundation\Models\UserTwoFactor;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\FactorsFixtures;

/*
 * Role grant and revoke (plan-WP-07 decision 19, R17; plan-WP-03 decision 5): a role off the list turns two-step on
 * in the same transaction, users.two_factor_required follows, the backstop never has to refuse. Races of two grants
 * and of a grant against a disable: Schema/Concurrency/FactorsRaceTest.
 */

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    FactorsFixtures::boot();
});

it('turns two-step on when a doctor with it off gets SUP, in the same transaction, audited', function (): void {
    $admin = FactorsFixtures::user(['ADM']);
    $doctor = FactorsFixtures::user(['DOC'], twoStepOn: false);

    $grant = app(GrantRole::class)->handle($doctor, 'SUP', $admin);
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

    $twoFactor = UserTwoFactor::query()->where('user_id', $doctor->id)->sole();
    expect($twoFactor->enabled)->toBeTrue()
        ->and($doctor->refresh()->two_factor_required)->toBeTrue()
        ->and($grant->granted_by)->toBe($admin->id)
        ->and(FactorsFixtures::audits($grant->id))->toBe(['user_role.granted'])
        ->and(FactorsFixtures::audits($twoFactor->id))->toContain('two_factor.forced_on')
        ->and(FactorsFixtures::events($doctor, 'two_step_on'))->toHaveCount(1);
});

it('leaves two-step off when the new role is on the list (DUT)', function (): void {
    $doctor = FactorsFixtures::user(['DOC'], twoStepOn: false);

    app(GrantRole::class)->handle($doctor, 'DUT');
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

    expect(UserTwoFactor::query()->where('user_id', $doctor->id)->value('enabled'))->toBeFalse()
        ->and($doctor->refresh()->two_factor_required)->toBeFalse();
});

it('reads the list in force: with the list narrowed to PAT, DUT turns it on too', function (): void {
    $doctor = FactorsFixtures::user(['DOC'], twoStepOn: false);
    app(SettingsService::class)->asSystem()->set('two_step.roles_may_disable', ['PAT', 'FAD', 'DOC'], SettingScope::global(), 'No duty doctors');
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

    app(GrantRole::class)->handle($doctor, 'DUT');

    expect(UserTwoFactor::query()->where('user_id', $doctor->id)->value('enabled'))->toBeTrue();
});

it('still refuses a role of another account kind (the database kind guard)', function (): void {
    $patient = FactorsFixtures::user(['PAT']);

    expect(fn () => app(GrantRole::class)->handle($patient, 'ADM'))->toThrow(QueryException::class, 'needs a staff account');
});

it('revokes a role: revoked_at on the grant, audited, the flag follows', function (): void {
    $doctor = FactorsFixtures::user(['DOC', 'SUP']);

    $ended = app(RevokeRole::class)->handle($doctor, 'SUP');
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

    expect($ended)->toBe(1)
        ->and(DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')->where('user_id', $doctor->id)
            ->where('roles.code', 'SUP')->whereNull('revoked_at')->count())->toBe(0)
        ->and($doctor->refresh()->two_factor_required)->toBeFalse();
});

it('turns two-step on when the last role goes (R17: no role may not have it off), so the commit passes', function (): void {
    $patient = FactorsFixtures::user(['PAT'], twoStepOn: false);

    app(RevokeRole::class)->handle($patient, 'PAT');
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

    expect(UserTwoFactor::query()->where('user_id', $patient->id)->value('enabled'))->toBeTrue();
});
