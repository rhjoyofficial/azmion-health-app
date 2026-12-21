<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Time\TestClock;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use App\Modules\Admin\Models\Area;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\Speciality;
use App\Modules\Foundation\Models\Role;
use App\Modules\Foundation\Models\UserRole;
use App\Modules\Foundation\SignIn\SignInFlow;
use App\Modules\Foundation\SignIn\Surface;
use Carbon\CarbonImmutable;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Database\Seeders\Foundation\PermissionCatalogueSeeder;
use Illuminate\Support\Facades\DB;

/**
 * Fixtures of the WP-09 settings tests (group A). A class, not Pest helper functions, so every test file can use them
 * without two files declaring the same global function (CLAUDE.md trap).
 */
final class SettingsFixtures
{
    /** A test-only int definition that may live at every scope level. */
    public const string KEY = 'test.minutes';

    /**
     * The clock, the catalogue, the test definition and a signed-in admin who may change every setting with a fresh
     * step-up (the behaviour tests are not about who may; SettingsVisibilityTest and the route tests are).
     */
    public static function boot(string $at = '2027-01-15 06:00:00'): TestClock
    {
        $clock = TestClock::install($at);
        test()->seed(SettingDefinitionSeeder::class);
        self::definition(self::KEY);
        test()->actingAs(User::factory()->create());
        FactorsFixtures::allowSettings();

        return $clock;
    }

    /**
     * Inserts a test definition (int 1 to 1000, default 15, every scope) with any column changed.
     *
     * @param  array<string, mixed>  $columns
     */
    public static function definition(string $key, array $columns = []): void
    {
        DB::table('setting_definitions')->insert([
            'key' => $key, 'group' => 'test', 'type' => 'int', 'default_value' => '15', 'min_value' => '1',
            'max_value' => '1000', 'allowed' => null, 'scope_types' => '{global,speciality,doctor,area,role}',
            'edit_permission' => 'settings.edit', 'takes_effect' => 'new_records', 'is_sensitive' => false,
            'needs_step_up' => false, 'step_up_class' => 'none', 'description_en' => 'Test only',
            ...$columns,
        ]);
    }

    /**
     * The settings routes: the clock, the catalogue and the permission catalogue (the real Gate decides, no fakes).
     */
    public static function bootRoutes(string $at = '2027-01-15 06:00:00'): TestClock
    {
        $clock = TestClock::install($at);
        test()->seed(SettingDefinitionSeeder::class);
        test()->seed(PermissionCatalogueSeeder::class);

        return $clock;
    }

    /**
     * A staff login holding these roles (permission-matrix.php decides what they may), signed in on the admin surface
     * through a real web device session; with a step-up confirmed now when $stepUp.
     *
     * @param  list<string>  $roles
     */
    public static function adminLogin(array $roles, bool $stepUp = false): User
    {
        $user = User::factory()->kind($roles === ['PU'] ? 'partner' : 'staff')->create();
        foreach ($roles as $code) {
            UserRole::factory()->code($code)->create(['user_id' => $user->id]);
        }
        $session = FlowsFixtures::webSession($user, Surface::Admin);
        if ($stepUp) {
            DB::table('device_sessions')->where('id', $session[SignInFlow::SESSION_DEVICE])
                ->update(['step_up_at' => CarbonImmutable::now()->format('Y-m-d H:i:s.uP')]);
        }
        test()->actingAs($user)->withSession($session);

        return $user;
    }

    /** @return array<string, string> the headers of an Inertia visit */
    public static function inertia(?string $referer = null): array
    {
        return array_filter([
            'X-Inertia' => 'true',
            'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
            'Referer' => $referer,
        ], fn (?string $value): bool => $value !== null);
    }

    /**
     * One real target of each scope type (plan-WP-09 decision 6: an override names a row that exists).
     *
     * @return array{doctor: string, speciality: string, area: string, role: string}
     */
    public static function targets(): array
    {
        return [
            // Not bookable: a bookable sample doctor would change what the sample-mode check counts (check 11).
            'doctor' => (string) Doctor::factory()->create(['is_bookable' => false])->getKey(),
            'speciality' => (string) Speciality::factory()->create()->getKey(),
            'area' => (string) Area::factory()->create()->getKey(),
            'role' => (string) Role::factory()->create()->getKey(),
        ];
    }
}
