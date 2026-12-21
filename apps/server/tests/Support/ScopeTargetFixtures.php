<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Admin\Models\Area;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\Speciality;
use App\Modules\Foundation\Models\Role;

/**
 * A setting override names a real target since plan-WP-09 decision 6 (`settings_scope_target_guard`): a test that
 * writes overrides with fixed ids makes those rows first, with exactly those ids.
 */
final class ScopeTargetFixtures
{
    /**
     * @param  list<string>  $doctors
     * @param  list<string>  $specialities
     * @param  list<string>  $areas  upazilas
     * @param  list<string>  $roles  custom staff roles
     */
    public static function make(array $doctors = [], array $specialities = [], array $areas = [], array $roles = []): void
    {
        foreach ($specialities as $id) {
            Speciality::factory()->create(['id' => $id]);
        }
        foreach ($doctors as $id) {
            // Not bookable: a bookable sample doctor would change what the sample-mode check counts (check 11).
            Doctor::factory()->create(['id' => $id, 'is_bookable' => false]);
        }
        foreach ($areas as $id) {
            Area::factory()->create(['id' => $id]);
        }
        foreach ($roles as $id) {
            Role::factory()->create(['id' => $id]);
        }
    }
}
