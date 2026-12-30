<?php

declare(strict_types=1);

use App\Core\DataRights\ErasureRun;
use App\Core\Notify\Models\Notification;
use App\Models\User;
use App\Modules\Foundation\Actions\GrantRole;
use App\Modules\Foundation\Actions\TombstoneLogin;
use App\Modules\Foundation\Jobs\StaffWithoutNumberJob;
use App\Modules\Foundation\Support\AccessProblem;
use App\Modules\Support\Actions\Notices\NoticeAddresses;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;

uses(RefreshDatabase::class);

/*
 * Where two people are needed, one human with two logins is known by the phone number (users_same_person). So a login that holds a staff
 * role always has one: no role without it, no door takes it away, and once a day the admins are told of a login that has none all the same.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    (new NotificationTemplateSeeder)->run();
    $this->admin = AccessFixtures::staff(['ADM'], 'Admin One');
});

/** A staff login by a door that asks for no number. */
function w12b_numberless(string $name = 'Karim Uddin'): User
{
    $user = AccessFixtures::staff(['FIN'], $name);
    DB::table('users')->where('id', $user->id)->update(['phone_hash' => null, 'phone_enc' => null, 'email' => "staff-{$user->id}@example.test"]);

    return $user->refresh();
}

/** How many notices this login has that name this member of the staff; without a name: all of them. */
function w12b_named(User $to, string $name = ''): int
{
    return Notification::query()->where('user_id', $to->id)->where('template_key', 'security.staff_without_number')->get()
        ->filter(fn (Notification $notice): bool => $name === '' || str_contains($notice->body_enc, $name))->count();
}

it('gives no staff role to a login without a number, and leaves nothing behind', function (): void {
    $user = User::factory()->kind('staff')->create();
    $audits = count(AccessFixtures::audits('user_role.granted'));

    expect(fn () => app(GrantRole::class)->handle($user, 'FIN', $this->admin))
        ->toThrow(fn (AccessProblem $no) => expect([$no->problem, $no->status, $no->words()])->toBe(['staff_without_number', 422, __('admin_access.problem.staff_without_number')]))
        ->and(DB::table('user_roles')->where('user_id', $user->id)->count())->toBe(0)
        ->and(AccessFixtures::audits('user_role.granted'))->toHaveCount($audits)
        ->and(__('admin_access.problem.staff_without_number'))->not->toContain('admin_access');
});

it('asks the row and not the copy in hand, which may be older', function (): void {
    $user = User::factory()->kind('staff')->withPhone()->create();
    DB::table('users')->where('id', $user->id)->update(['phone_hash' => null, 'phone_enc' => null]);

    expect(fn () => app(GrantRole::class)->handle($user, 'FIN', $this->admin))->toThrow(AccessProblem::class, 'staff_without_number');
});

it('gives the role to a login with a number, and a role of a patient or a doctor also without', function (): void {
    foreach ([['staff', 'FIN', true], ['patient', 'PAT', false], ['doctor', 'DOC', false]] as [$kind, $role, $withNumber]) {
        $user = $withNumber ? User::factory()->kind($kind)->withPhone()->create() : User::factory()->kind($kind)->create();
        app(GrantRole::class)->handle($user, $role, $this->admin);
        expect(DB::table('user_roles')->where('user_id', $user->id)->whereNull('revoked_at')->count())->toBe(1, $role);
    }
});

it('takes the number of a login only together with its roles', function (): void {
    $user = AccessFixtures::staff(['FIN', 'OPS'], null);
    app(TombstoneLogin::class)->handle($user, new ErasureRun('data_rights', 'test', 'test', (string) Str::uuid7()));

    expect(DB::table('users')->where('id', $user->id)->value('phone_hash'))->toBeNull()
        ->and(DB::table('user_roles')->where('user_id', $user->id)->whereNull('revoked_at')->count())->toBe(0);
});

it('tells every admin once a day which active login with a staff role has no number', function (): void {
    $other = AccessFixtures::staff(['ADM'], 'Admin Two');
    $karim = w12b_numberless();
    w12b_numberless('Salma Khatun');

    dispatch_sync(new StaffWithoutNumberJob);
    dispatch_sync(new StaffWithoutNumberJob);
    foreach ([$this->admin, $other] as $admin) {
        expect([w12b_named($admin), w12b_named($admin, 'Karim Uddin'), w12b_named($admin, 'Salma Khatun')])->toBe([2, 1, 1]);
    }

    $notice = Notification::query()->where('user_id', $this->admin->id)->get()->sole(fn (Notification $one): bool => str_contains($one->body_enc, 'Karim Uddin'));
    expect(app(NoticeAddresses::class)->of('admin', [$notice]))->toBe([$notice->id => "/admin/staff/{$karim->id}"]);

    $this->clock->advance('1 day');
    dispatch_sync(new StaffWithoutNumberJob);
    expect(w12b_named($this->admin))->toBe(4);
});

it('names nobody with a number, without a role, locked, or of another kind', function (): void {
    AccessFixtures::staff(['OPS'], 'Has A Number');
    $noRole = w12b_numberless('No Role');
    DB::table('user_roles')->where('user_id', $noRole->id)->update(['revoked_at' => now()]);
    DB::table('users')->where('id', w12b_numberless('Is Locked')->id)->update(['status' => 'locked']);
    User::factory()->kind('patient')->create();

    dispatch_sync(new StaffWithoutNumberJob);

    expect(w12b_named($this->admin))->toBe(0);
});
