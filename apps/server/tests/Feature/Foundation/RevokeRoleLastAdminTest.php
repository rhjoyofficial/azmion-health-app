<?php

declare(strict_types=1);

use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Foundation\Actions\RevokeRole;
use Illuminate\Support\Facades\DB;
use Tests\Support\FactorsFixtures;

/*
 * RevokeRole never leaves the system without an active admin (verifier round 1, finding 6; the rule of LockAccount,
 * decision 30 / R16): taking ADM from the last active admin is 409 `last_admin` and writes nothing. Two revokes at
 * once: Schema/Concurrency/RevokeRaceTest.
 */

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    FactorsFixtures::boot();
});

function revokeLastAdminActive(User $user): bool
{
    return DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
        ->where('user_id', $user->id)->where('roles.code', 'ADM')->whereNull('revoked_at')->exists();
}

it('refuses to take ADM from the last active admin: 409 last_admin, nothing written', function (): void {
    $last = FactorsFixtures::user(['ADM']);

    $problem = FactorsFixtures::problem(fn () => app(RevokeRole::class)->handle($last, 'ADM'));

    expect($problem?->problem)->toBe('last_admin')
        ->and($problem?->status)->toBe(409)
        ->and(revokeLastAdminActive($last))->toBeTrue()
        ->and(DB::table('audit_logs')->where('action', 'user_role.revoked')->count())->toBe(0);
});

it('takes ADM away while another active admin remains', function (): void {
    $first = FactorsFixtures::user(['ADM']);
    FactorsFixtures::user(['ADM']);

    expect(app(RevokeRole::class)->handle($first, 'ADM'))->toBe(1)
        ->and(revokeLastAdminActive($first))->toBeFalse();
});

it('a locked admin is not another active admin', function (): void {
    $active = FactorsFixtures::user(['ADM']);
    $locked = FactorsFixtures::user(['ADM']);
    $locked->forceFill(['status' => 'locked'])->save();

    expect(FactorsFixtures::problem(fn () => app(RevokeRole::class)->handle($active, 'ADM'))?->problem)->toBe('last_admin')
        // Taking ADM from the locked one leaves the active admin in place: allowed.
        ->and(app(RevokeRole::class)->handle($locked->refresh(), 'ADM'))->toBe(1);
});

it('other roles of the last admin may still be taken away', function (): void {
    $last = FactorsFixtures::user(['ADM', 'OPS']);

    expect(app(RevokeRole::class)->handle($last, 'OPS'))->toBe(1)
        ->and(revokeLastAdminActive($last))->toBeTrue();
});
