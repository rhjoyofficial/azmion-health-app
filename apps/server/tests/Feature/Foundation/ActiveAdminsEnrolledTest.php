<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Foundation\Actions\RevokeRole;
use App\Modules\Foundation\Support\ActiveAdmins;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\FactorsFixtures;

/*
 * The last-admin count ignores admins who cannot sign in (plan-WP-09 decision 36, review R6): ActiveAdmins::othersThan()
 * counts a user only when the account is active, holds an active ADM grant AND has an enrolled second step (a
 * user_two_factor row, enabled, no open enrolment window, and a factor on file: users.pin_hash for method pin,
 * secret_enc for totp). Before, an ADM holder who never enrolled, or whose second step was just reset, let the real
 * last admin be revoked or locked. lockAll() still locks every ADM holder.
 */

beforeEach(function (): void {
    FactorsFixtures::boot();
});

function activeAdminsOthers(User $except): int
{
    return app(ActiveAdmins::class)->othersThan($except->id);
}

it('counts another admin whose second step is enrolled, by PIN or by authenticator', function (): void {
    $me = FactorsFixtures::user(['ADM']);
    FactorsFixtures::user(['ADM']);
    FactorsFixtures::user(['ADM'], method: 'totp');

    expect(activeAdminsOthers($me))->toBe(2);
});

it('does not count an admin with no second step row', function (): void {
    $me = FactorsFixtures::user(['ADM']);
    $other = FactorsFixtures::user(['ADM']);
    DB::table('user_two_factor')->where('user_id', $other->id)->delete();

    expect(activeAdminsOthers($me))->toBe(0);
});

it('does not count an admin whose second step is switched off', function (): void {
    $me = FactorsFixtures::user(['ADM']);
    FactorsFixtures::user(['ADM'], twoStepOn: false);

    expect(activeAdminsOthers($me))->toBe(0);
});

it('does not count an admin inside an open enrolment window (never enrolled, or just reset)', function (): void {
    $me = FactorsFixtures::user(['ADM']);
    $other = FactorsFixtures::user(['ADM']);
    DB::table('user_two_factor')->where('user_id', $other->id)->update([
        'enrol_until' => CarbonImmutable::now()->addDay()->format('Y-m-d H:i:s.uP'),
        'enrol_opened_by' => $me->id,
    ]);

    expect(activeAdminsOthers($me))->toBe(0);
});

it('does not count an admin on method pin with no PIN on file', function (): void {
    $me = FactorsFixtures::user(['ADM']);
    FactorsFixtures::user(['ADM'], pin: null);

    expect(activeAdminsOthers($me))->toBe(0);
});

it('refuses to take ADM from the last admin who can sign in, while another holder has not enrolled', function (): void {
    $last = FactorsFixtures::user(['ADM']);
    FactorsFixtures::user(['ADM'], twoStepOn: false);

    $problem = FactorsFixtures::problem(fn () => app(RevokeRole::class)->handle($last, 'ADM'));

    expect($problem?->problem)->toBe('last_admin');
});

it('still locks every ADM holder, enrolled or not', function (): void {
    $enrolled = FactorsFixtures::user(['ADM']);
    $notEnrolled = FactorsFixtures::user(['ADM'], twoStepOn: false);

    expect(app(ActiveAdmins::class)->ids())->toEqualCanonicalizing([$enrolled->id, $notEnrolled->id]);
});
