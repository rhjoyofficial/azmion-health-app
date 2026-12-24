<?php

declare(strict_types=1);

use App\Modules\Foundation\Support\PermissionKeys;
use App\Modules\Foundation\Support\PermissionSet;
use Database\Seeders\Foundation\PermissionCatalogueSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\Support\FactorsFixtures;
use Tests\Support\FlowsFixtures;

/*
 * The permissions of the doctor pages (plan-WP-11 decision 54): two new keys that only the duty roles hold, and the two
 * doctor approval keys, which no operations user holds until an admin gives them.
 */

beforeEach(function (): void {
    $this->seed(PermissionCatalogueSeeder::class);
});

/** @return list<string> the role codes that hold a key after the seed */
function wp11k_holders(string $key): array
{
    return DB::table('role_permissions')
        ->join('roles', 'roles.id', '=', 'role_permissions.role_id')
        ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
        ->where('permissions.key', $key)->orderBy('roles.code')->pluck('roles.code')->all();
}

it('gives the duty status and the shift swap to the duty doctor and the supervisor only', function (string $key): void {
    $row = DB::table('permissions')->where('key', $key)->first();

    expect($row?->module)->toBe('M03')
        ->and($row?->touches_health_data)->toBeFalse()
        ->and(wp11k_holders($key))->toBe(['DUT', 'SUP']);
})->with(['doctors.duty_status.set_own', 'doctors.shift_swaps.request_own']);

it('gives the two doctor approval keys to the medical lead and the admin, and to no operations user', function (string $key): void {
    expect(wp11k_holders($key))->toBe(['ADM', 'ML']);
})->with(['doctors.applications.decide', 'doctors.credentials.approve']);

it('answers the Gate the same way for a signed-in person of each role', function (): void {
    FlowsFixtures::boot();
    app(PermissionSet::class)->flush();
    $may = fn (string $role): array => array_values(array_filter(
        ['doctors.applications.decide', 'doctors.credentials.approve', 'doctors.duty_status.set_own', 'doctors.shift_swaps.request_own'],
        fn (string $key): bool => Gate::forUser(FactorsFixtures::user([$role]))->allows($key),
    ));

    expect($may('OPS'))->toBe([])
        ->and($may('DOC'))->toBe([])
        ->and($may('DUT'))->toBe(['doctors.duty_status.set_own', 'doctors.shift_swaps.request_own'])
        ->and($may('ML'))->toBe(['doctors.applications.decide', 'doctors.credentials.approve']);
});

it('has a constant for every key the doctor pages ask for, so no route spells one by hand', function (): void {
    expect(array_diff([
        'doctors.application.submit_own', 'doctors.applications.decide', 'doctors.doctors.suspend',
        'doctors.credentials.upload_own', 'doctors.credentials.approve', 'doctors.schedule.edit_own',
        'doctors.schedules.edit_any', 'doctors.roster.manage', 'doctors.duty_status.set_own',
        'doctors.shift_swaps.request_own', 'doctors.specialities.manage', 'payments.settings.change',
    ], PermissionKeys::all()))->toBe([])
        ->and(array_unique(PermissionKeys::all()))->toHaveCount(count(PermissionKeys::all()));
});
