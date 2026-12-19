<?php

declare(strict_types=1);

use App\Core\Audit\AuditContext;
use App\Core\Auth\Contracts\PermissionLookup;
use App\Core\Ui\SharedUiProps;
use App\Models\User;
use App\Modules\Foundation\Http\Middleware\SetActiveRole;
use App\Modules\Foundation\Models\UserRole;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\PermissionKeys;
use App\Modules\Foundation\Support\PermissionSet;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Database\Seeders\Foundation\PermissionCatalogueSeeder;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Inertia\Inertia;
use Tests\Support\AdminGrants;
use Tests\Support\FlowsFixtures;

/*
 * Permission sets, the Gate and the active role (plan-WP-07 decisions 34, R9, R21; AD-03 server part).
 * The permission catalogue is seeded from database/data/permission-matrix.php before each test.
 */

beforeEach(function (): void {
    $this->seed(PermissionCatalogueSeeder::class);
    $this->seed(SettingDefinitionSeeder::class); // the session rules read their limits (group C)
    // Group A registers the 14 named limiters; until they are in this tree, a stand-in keeps `throttle:api` resolvable.
    if (RateLimiter::limiter('api') === null) {
        RateLimiter::for('api', fn () => Limit::none());
    }
});

/** A login of $kind holding the system roles $codes (and $revoked as revoked grants). */
function permsUser(string $kind, array $codes, array $revoked = []): User
{
    $user = User::factory()->kind($kind)->create();
    foreach ($codes as $code) {
        UserRole::factory()->code($code)->create(['user_id' => $user->id]);
    }
    foreach ($revoked as $code) {
        UserRole::factory()->code($code)->create(['user_id' => $user->id, 'revoked_at' => now()]);
    }

    return $user;
}

/** @return list<string> sorted keys the matrix grants to any of $codes */
function permsGrantedTo(array $codes): array
{
    $order = ['PAT', 'FAD', 'DEP', 'CG', 'DOC', 'DUT', 'SUP', 'HW', 'PU', 'OPS', 'FIN', 'CE', 'ML', 'ADM', 'APR'];
    $keys = [];
    foreach (PermissionCatalogueSeeder::matrix() as $row) {
        $letters = array_combine($order, explode(' ', (string) $row['letters']));
        foreach ($codes as $code) {
            if (in_array($letters[$code][0], ['A', 'O', 'S', 'R'], true)) {
                $keys[] = (string) $row['key'];
            }
        }
    }
    $keys = array_values(array_unique($keys));
    sort($keys);

    return $keys;
}

/** Queries run by $work that read the role tables. */
function permsRoleQueries(Closure $work): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $work();
    $count = count(array_filter(DB::getQueryLog(), fn (array $q): bool => str_contains($q['query'], 'user_roles') || str_contains($q['query'], 'permissions')));
    DB::disableQueryLog();

    return $count;
}

function permsPropsOf(TestResponse $response): array
{
    return $response->viewData('page')['props'];
}

describe('PermissionSet', function (): void {
    it('is the bound permission lookup (the fail-closed default is replaced)', function (): void {
        expect(app(PermissionLookup::class))->toBeInstanceOf(PermissionSet::class);
    });

    it('answers the union of the active roles, sorted, without revoked roles', function (): void {
        $user = permsUser('staff', ['OPS', 'FIN'], revoked: ['ADM']);

        $keys = app(PermissionLookup::class)->permissionsFor($user);

        expect($keys)->toBe(permsGrantedTo(['OPS', 'FIN']))
            ->and($keys)->not->toContain('foundation.roles.manage')
            ->and(app(PermissionSet::class)->rolesFor($user))->toBe(['FIN', 'OPS']);
    });

    it('answers nothing for a user without an active role', function (): void {
        $user = permsUser('staff', [], revoked: ['ADM']);

        expect(app(PermissionLookup::class)->permissionsFor($user))->toBe([])
            ->and(app(PermissionSet::class)->rolesFor($user))->toBe([]);
    });

    it('loads roles and permissions in one query per request and serves the next request from the cache', function (): void {
        $user = permsUser('staff', ['ADM']);
        $set = app(PermissionSet::class);

        $first = permsRoleQueries(function () use ($set, $user): void {
            $set->permissionsFor($user);
            $set->rolesFor($user);
            $set->permissionsFor($user);
        });

        app()->forgetScopedInstances();
        $next = permsRoleQueries(fn () => app(PermissionSet::class)->permissionsFor($user));

        expect($first)->toBe(1)
            ->and($next)->toBe(0);
    });

    it('bumps the version on a role grant through the model, so the next read sees it', function (): void {
        $user = permsUser('staff', ['CE']);
        $before = app(PermissionSet::class)->permissionsFor($user);

        UserRole::factory()->code('ADM')->create(['user_id' => $user->id]);
        app()->forgetScopedInstances();

        expect($before)->not->toContain('foundation.roles.manage')
            ->and(app(PermissionSet::class)->permissionsFor($user))->toContain('foundation.roles.manage');
    });

    it('sees a role permission change once a writer calls flush()', function (): void {
        $user = permsUser('staff', ['APR']);
        expect(app(PermissionSet::class)->permissionsFor($user))->not->toContain('foundation.roles.manage');

        DB::table('role_permissions')->insert([
            'role_id' => DB::table('roles')->where('code', 'APR')->value('id'),
            'permission_id' => DB::table('permissions')->where('key', 'foundation.roles.manage')->value('id'),
        ]);
        app(PermissionSet::class)->flush();

        expect(app(PermissionSet::class)->permissionsFor($user))->toContain('foundation.roles.manage');
    });

    it('survives a serializing cache store (CLAUDE.md: the array store never serializes)', function (): void {
        config(['cache.default' => 'file']);
        Cache::store('file')->flush();
        try {
            $user = permsUser('staff', ['ML', 'CE']);
            $expected = permsGrantedTo(['ML', 'CE']);

            expect(app(PermissionSet::class)->permissionsFor($user))->toBe($expected);

            app()->forgetScopedInstances();
            $queries = permsRoleQueries(function () use ($user, &$fromFile): void {
                $fromFile = app(PermissionSet::class)->permissionsFor($user);
            });

            expect($queries)->toBe(0)
                ->and($fromFile)->toBe($expected)
                ->and(app(PermissionSet::class)->rolesFor($user))->toBe(['CE', 'ML']);
        } finally {
            Cache::store('file')->flush();
        }
    });

    it('knows the catalogue keys from the matrix file without touching a table', function (): void {
        $queries = permsRoleQueries(function () use (&$answers): void {
            $answers = [
                PermissionSet::isCatalogueKey('foundation.audit.read'),
                PermissionSet::isCatalogueKey('view'),
                PermissionSet::isCatalogueKey('foundation.audit.write'),
            ];
        });

        expect($answers)->toBe([true, false, false])
            ->and($queries)->toBe(0);
        foreach (PermissionKeys::all() as $key) {
            expect(PermissionSet::isCatalogueKey($key))->toBeTrue();
        }
    });
});

describe('the Gate', function (): void {
    it('answers a catalogue key from the permission set', function (): void {
        $admin = permsUser('staff', ['ADM']);
        $editor = permsUser('staff', ['CE']);
        $lead = permsUser('staff', ['ML']);

        expect(Gate::forUser($admin)->allows('foundation.audit.read'))->toBeTrue()
            ->and(Gate::forUser($editor)->allows('foundation.audit.read'))->toBeFalse()
            ->and(Gate::forUser($editor)->allows(PermissionKeys::SETTINGS_EDIT_CONTENT))->toBeTrue()
            ->and(Gate::forUser($lead)->allows(PermissionKeys::SETTINGS_EDIT_CLINICAL))->toBeTrue()
            ->and(Gate::forUser($lead)->allows(PermissionKeys::SETTINGS_EDIT))->toBeFalse();
    });

    it('leaves an ability outside the catalogue to its own definition or policy, reading no table (R21)', function (): void {
        Gate::define('perms-test-ability', fn (User $user): bool => true);
        $user = permsUser('patient', []);

        $queries = permsRoleQueries(function () use ($user, &$allowed, &$undefined): void {
            $allowed = Gate::forUser($user)->allows('perms-test-ability');
            $undefined = Gate::forUser($user)->allows('perms-undefined-ability');
        });

        expect($allowed)->toBeTrue()
            ->and($undefined)->toBeFalse()
            ->and($queries)->toBe(0);
    });

    it('denies a catalogue key the database does not hold yet (fail closed)', function (): void {
        $admin = permsUser('staff', ['ADM']);
        $id = DB::table('permissions')->where('key', 'foundation.audit.read')->value('id');
        AdminGrants::unguarded(fn () => DB::table('role_permissions')->where('permission_id', $id)->delete());
        DB::table('permissions')->where('id', $id)->delete();
        app(PermissionSet::class)->flush();

        expect(Gate::forUser($admin)->allows('foundation.audit.read'))->toBeFalse();
    });
});

describe('GET /api/v1/me/permissions', function (): void {
    it('answers the keys of a signed-in app user', function (): void {
        $user = permsUser('patient', ['PAT']);
        $token = FlowsFixtures::bareToken($user, ['app:patient']);

        $this->withToken($token)->getJson('/api/v1/me/permissions')
            ->assertOk()
            ->assertExactJson(['data' => ['permissions' => permsGrantedTo(['PAT'])]]);
    });

    it('refuses a request without a token', function (): void {
        $this->getJson('/api/v1/me/permissions')->assertUnauthorized();
    });

    it('refuses a token without an app ability', function (): void {
        $user = permsUser('patient', ['PAT']);
        $token = FlowsFixtures::bareToken($user, ['partner:x:orders']);

        $this->withToken($token)->getJson('/api/v1/me/permissions')->assertForbidden();
    });

    it('refuses a user who holds no role (no permission to see menus)', function (): void {
        $user = permsUser('patient', []);
        $token = FlowsFixtures::bareToken($user, ['app:patient']);

        $this->withToken($token)->getJson('/api/v1/me/permissions')->assertForbidden();
    });

    it('refuses a session sign-in: bearer tokens only (R8)', function (): void {
        $user = permsUser('patient', ['PAT']);

        $this->actingAs($user)->getJson('/api/v1/me/permissions')->assertUnauthorized();
    });
});

describe('the shared Inertia prop auth.permissions', function (): void {
    it('carries the keys of the signed-in user', function (): void {
        Route::middleware('web')->get('/_perms-test/page', fn () => Inertia::render('website/holding'));
        $user = permsUser('doctor', ['DOC']);

        $props = permsPropsOf($this->actingAs($user)->get('/_perms-test/page')->assertOk());

        expect($props['auth']['permissions'])->toBe(permsGrantedTo(['DOC']));
    });
});

describe('SetActiveRole (AD-03)', function (): void {
    beforeEach(function (): void {
        Route::middleware(['web', SetActiveRole::class])->get('/_perms-test/active-role', fn () => [
            'session' => session(SharedUiProps::ACTIVE_ROLE_SESSION_KEY),
            'audit' => app(AuditContext::class)->actorRole(),
        ]);
    });

    it('picks the default by the fixed order ADM, ML, FIN, OPS, CE, APR, HW and keeps it in the session', function (array $codes, string $expected): void {
        $user = permsUser('staff', $codes);

        $this->actingAs($user)->get('/_perms-test/active-role')
            ->assertOk()
            ->assertExactJson(['session' => $expected, 'audit' => $expected]);
    })->with([
        'ADM first' => [['OPS', 'FIN', 'ADM'], 'ADM'],
        'ML before FIN' => [['FIN', 'ML'], 'ML'],
        'FIN before OPS' => [['OPS', 'FIN'], 'FIN'],
        'OPS before CE' => [['CE', 'OPS'], 'OPS'],
        'CE before APR' => [['APR', 'CE'], 'CE'],
        'APR before HW' => [['HW', 'APR'], 'APR'],
        'HW alone' => [['HW'], 'HW'],
    ]);

    it('uses the only role of a login outside the staff order', function (string $kind, string $code): void {
        $user = permsUser($kind, [$code]);

        $this->actingAs($user)->get('/_perms-test/active-role')->assertExactJson(['session' => $code, 'audit' => $code]);
    })->with([['partner', 'PU'], ['doctor', 'DOC'], ['patient', 'PAT']]);

    it('keeps a chosen role the user still holds', function (): void {
        $user = permsUser('staff', ['ADM', 'FIN']);

        $this->actingAs($user)->withSession([SharedUiProps::ACTIVE_ROLE_SESSION_KEY => 'FIN'])->get('/_perms-test/active-role')
            ->assertExactJson(['session' => 'FIN', 'audit' => 'FIN']);
    });

    it('replaces a chosen role the user no longer holds', function (): void {
        $user = permsUser('staff', ['OPS'], revoked: ['ADM']);

        $this->actingAs($user)->withSession([SharedUiProps::ACTIVE_ROLE_SESSION_KEY => 'ADM'])->get('/_perms-test/active-role')
            ->assertExactJson(['session' => 'OPS', 'audit' => 'OPS']);
    });

    it('clears the session key for a user without roles and does nothing for a guest', function (): void {
        $user = permsUser('staff', [], revoked: ['ADM']);

        $this->actingAs($user)->withSession([SharedUiProps::ACTIVE_ROLE_SESSION_KEY => 'ADM'])->get('/_perms-test/active-role')
            ->assertExactJson(['session' => null, 'audit' => null]);
        auth()->logout();
        $this->get('/_perms-test/active-role')->assertExactJson(['session' => null, 'audit' => null]);
    });
});

describe('POST /admin/active-role', function (): void {
    it('switches to a role the user holds and never changes the permissions', function (): void {
        $user = permsUser('staff', ['ADM', 'FIN']);
        $before = app(PermissionLookup::class)->permissionsFor($user);

        $this->actingAs($user)->withSession(FlowsFixtures::webSession($user, Surface::Admin))->from('/admin')->post('/admin/active-role', ['role' => 'FIN'])
            ->assertRedirect('/admin')
            ->assertSessionHas(SharedUiProps::ACTIVE_ROLE_SESSION_KEY, 'FIN');

        app()->forgetScopedInstances();
        expect(app(PermissionLookup::class)->permissionsFor($user))->toBe($before);
    });

    it('refuses a role the user does not hold', function (string $role): void {
        $user = permsUser('staff', ['FIN'], revoked: ['ADM']);

        $this->actingAs($user)->withSession([SharedUiProps::ACTIVE_ROLE_SESSION_KEY => 'FIN', ...FlowsFixtures::webSession($user, Surface::Admin)])->from('/admin')
            ->post('/admin/active-role', ['role' => $role])
            ->assertRedirect('/admin')
            ->assertSessionHasErrors('role')
            ->assertSessionHas(SharedUiProps::ACTIVE_ROLE_SESSION_KEY, 'FIN');
    })->with(['revoked' => 'ADM', 'never held' => 'OPS', 'not a role' => 'ROOT']);

    it('sends a guest to the admin sign-in', function (): void {
        $this->post('/admin/active-role', ['role' => 'ADM'])->assertRedirect('/admin/sign-in');
    });

    it('refuses a user who holds no role', function (): void {
        $user = permsUser('staff', [], revoked: ['ADM']);

        $this->actingAs($user)->withSession(FlowsFixtures::webSession($user, Surface::Admin))->post('/admin/active-role', ['role' => 'ADM'])->assertForbidden();
    });
});
