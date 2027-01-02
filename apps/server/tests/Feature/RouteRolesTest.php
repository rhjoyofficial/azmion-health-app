<?php

declare(strict_types=1);

use App\Core\Files\Models\StoredFile;
use App\Core\Settings\Models\SettingDefinition;
use App\Core\Settings\SettingsWithoutEffect;
use App\Models\User;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\ScheduleException;
use App\Modules\Payments\Models\DoctorFeeOffer;
use Database\Factories\Doctors\DoctorCredentialFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\RouteTable;

uses(RefreshDatabase::class);

/*
 * Who may call each route (plan-WP-26 part 6). tests/Schema/route-roles.txt holds one line for each address: the roles that come through its
 * doors, the key that opens it, and what else is asked there. A door that moves shows as a red line here: change the line by hand and say in
 * the commit why this role may, or may not any more.
 */

const ROUTE_ROLES = 'tests/Schema/route-roles.txt';

/** A record of this caller where somebody can own one, for the eighteen doors that ask about a record. @return array<string, Closure(User, RoutingRoute): mixed> */
function rrt_records(): array
{
    $doctor = fn (User $user): Doctor => Doctor::query()->where('user_id', $user->id)->first() ?? Doctor::factory()->create();

    return [
        'doctor' => $doctor,
        'exception' => fn (User $user): ScheduleException => ScheduleException::factory()->create(['doctor_id' => $doctor($user)->id]),
        'setting' => fn (): SettingDefinition => SettingDefinition::query()->where('edit_permission', 'settings.edit')->orderBy('key')->get()
            ->firstOrFail(fn (SettingDefinition $setting): bool => ! SettingsWithoutEffect::has($setting->key)),
        // Not stored: a doctor has one open offer at a time, and the door reads only whose it is and who made it.
        'offer' => fn (User $user, RoutingRoute $route): DoctorFeeOffer => DoctorFeeOffer::factory()->make([
            'doctor_id' => $doctor($user)->id, 'made_by_side' => str_contains(implode(' ', $route->gatherMiddleware()), ':answer,offer') ? 'admin' : 'doctor',
        ]),
        'file' => function (User $user) use ($doctor): StoredFile {
            $photo = DoctorCredentialFactory::sampleFileId();
            DB::table('files')->where('id', $photo)->update(['mime' => 'image/jpeg']);
            DB::table('doctors')->where('id', $doctor($user)->id)->update(['photo_file_id' => $photo]);

            return StoredFile::query()->findOrFail($photo);
        },
    ];
}

it('lets through each door exactly the roles that stand in the list', function (): void {
    AccessFixtures::boot();
    $now = (new RouteTable(rrt_records()))->lines();
    $file = base_path(ROUTE_ROLES);
    $listed = is_file($file) ? explode("\n", trim((string) file_get_contents($file))) : [];
    if ($now !== $listed) {
        // The whole list of now, for whoever has to compare it.
        file_put_contents(storage_path('logs/route-roles.txt'), implode("\n", $now)."\n");
    }

    expect(count($now))->toBeGreaterThan(1300)
        ->and(array_slice(array_values(array_diff($now, $listed)), 0, 30))->toBe([], 'these doors stand otherwise, or not at all, in '.ROUTE_ROLES)
        ->and(array_slice(array_values(array_diff($listed, $now)), 0, 30))->toBe([], 'these lines of '.ROUTE_ROLES.' are true no more');
});
