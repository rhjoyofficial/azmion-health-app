<?php

declare(strict_types=1);

use App\Core\Database\RuntimeAccount;
use App\Modules\Calls\Models\CallMessage;
use App\Modules\Foundation\Backups\QuietMoment;
use Database\Seeders\Foundation\PermissionCatalogueSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\DatabaseHardening;
use Tests\Support\SmallAccount;

/*
 * What somebody can do who holds the account of the app on a server (infra/server/postgres/runtime-account.sql, migrations 2026_12_31_025050 to
 * 025053). It reads and writes rows; the locks on the audit log, the books and the rights must hold also against it. Every way around a
 * lock that was found has its test here.
 */

/** The functions we wrote ourselves, without those of the extensions. */
const SMALL25_OWN = "p.pronamespace = 'public'::regnamespace AND p.prokind IN ('f', 'p')
    AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_proc'::regclass AND d.objid = p.oid AND d.deptype = 'e')";

/** Runs $work as the small account, with this door set to on. What is refused is rolled back. */
function small25_withDoor(string $name, ?string $door, Closure $work): mixed
{
    return DB::transaction(function () use ($name, $door, $work): mixed {
        SmallAccount::stepIn($name);
        if ($door !== null) {
            DB::select('SELECT set_config(?, ?, true)', [$door, 'on']);
        }
        $answer = $work();
        SmallAccount::stepOut();
        DB::select("SELECT set_config('dorodi.sample_reset', '', true), set_config('dorodi.permission_seed', '', true)");

        return $answer;
    });
}

/** A right the admin role has, and one it has not. @return array{0: string, 1: string, 2: string} role, held, not held */
function small25_rights(): array
{
    (new PermissionCatalogueSeeder)->run();
    $admin = (string) DB::table('roles')->where('code', 'ADM')->value('id');
    $held = DB::table('role_permissions')->where('role_id', $admin)->pluck('permission_id');

    return [$admin, (string) $held->first(), (string) DB::table('permissions')->whereNotIn('id', $held)->value('id')];
}

describe('the place where a function looks for its tables', function (): void {
    it('is fixed for every function that reads one, also for those that come later', function (): void {
        $open = DB::select('SELECT p.oid::regprocedure::text AS name FROM pg_proc p JOIN pg_language l ON l.oid = p.prolang
            WHERE '.SMALL25_OWN." AND (l.lanname <> 'sql' OR p.provolatile <> 'i')
              AND NOT coalesce(p.proconfig, '{}') @> ARRAY['search_path=pg_catalog, public, pg_temp'] ORDER BY 1");

        expect(array_column($open, 'name'))->toBe([], 'write SET search_path = pg_catalog, public, pg_temp behind LANGUAGE in these functions');
    });

    it('is not what current_schema() says any more, so no function asks that', function (): void {
        // The first place is pg_catalog now: a guard that looks for "the tables of the current schema" would find none, and let everything through.
        $asks = DB::select('SELECT p.proname AS name FROM pg_proc p WHERE '.SMALL25_OWN." AND p.prosrc ~* 'current_schema' ORDER BY 1");

        expect(array_column($asks, 'name'))->toBe([], "write 'public' in these functions");
    });

    it('so a table of one\'s own in front of ours deceives no guard', function (): void {
        [$admin, $held, $free] = small25_rights();
        $name = SmallAccount::make();

        schemaRefuses(fn () => small25_withDoor($name, null, function () use ($admin, $held): void {
            DB::statement('CREATE TEMP TABLE roles (LIKE public.roles)');
            DB::table('public.role_permissions')->where('role_id', $admin)->where('permission_id', $held)->delete();
        }), 'a grant of the admin role is never removed');
        schemaRefuses(fn () => small25_withDoor($name, null, function () use ($admin, $free): void {
            DB::statement('CREATE TEMP TABLE roles (LIKE public.roles)');
            DB::table('public.role_permissions')->insert(['role_id' => $admin, 'permission_id' => $free]);
        }), 'the admin role gets grants only from the permission catalogue seeder');
    });
});

describe('the doors of the sample people and of the seeders', function (): void {
    it('open for the owner and stay shut for the small account, whatever it sets', function (): void {
        $line = CallMessage::factory()->create();
        DB::table('persons')->where('id', DB::table('consults')->where('id', $line->consult_id)->value('person_id'))->update(['is_sample' => true]);
        $name = SmallAccount::make();
        $delete = fn (): int => DB::table('call_messages')->where('id', $line->id)->delete();

        schemaRefuses(fn () => small25_withDoor($name, 'dorodi.sample_reset', $delete), 'append-only table call_messages: DELETE refused');
        DB::select("SELECT set_config('dorodi.sample_reset', 'on', true)");
        expect($delete())->toBe(1);
        DB::select("SELECT set_config('dorodi.sample_reset', '', true)");
    });

    it('give the admin role no right from the small account', function (): void {
        [$admin, , $free] = small25_rights();
        $name = SmallAccount::make();
        $grant = fn (): bool => DB::table('role_permissions')->insert(['role_id' => $admin, 'permission_id' => $free]);

        schemaRefuses(fn () => small25_withDoor($name, 'dorodi.permission_seed', $grant), 'the admin role gets grants only from the permission catalogue seeder');
    });

    it('stay shut also when a deletion runs on into another table, which the database does as the owner', function (): void {
        DB::unprepared(<<<'SQL'
            CREATE TABLE small25_books (id int PRIMARY KEY);
            CREATE TABLE small25_pages (book_id int REFERENCES small25_books (id) ON DELETE CASCADE);
            INSERT INTO small25_books VALUES (1);
            INSERT INTO small25_pages VALUES (1);
            CREATE FUNCTION small25_guard() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, public, pg_temp AS $$
            BEGIN
                IF owner_door_open('dorodi.sample_reset', TG_RELID) THEN
                    RETURN OLD;
                END IF;
                RAISE EXCEPTION 'refused for %, signed in as %', current_user, session_user;
            END;
            $$;
            CREATE TRIGGER small25_guard BEFORE DELETE ON small25_pages FOR EACH ROW EXECUTE FUNCTION small25_guard();
            SQL);
        $name = SmallAccount::make();
        $owner = (string) DB::scalar('SELECT current_user');
        $delete = fn (): int => DB::table('small25_books')->delete();

        schemaRefuses(fn () => small25_withDoor($name, 'dorodi.sample_reset', $delete), "refused for {$owner}, signed in as {$name}");
        DB::select("SELECT set_config('dorodi.sample_reset', 'on', true)");
        expect($delete())->toBe(1);
        DB::select("SELECT set_config('dorodi.sample_reset', '', true)");
    });

    it('are asked for in one place only', function (): void {
        $readers = fn (string $words): array => DB::table('pg_proc')->whereRaw('pronamespace = ?::regnamespace', ['public'])->where('prokind', 'f')
            ->whereRaw('prosrc ~ ?', [$words])->orderBy('proname')->pluck('proname')->all();

        expect($readers("current_setting\\('dorodi\\.(sample_reset|permission_seed)'"))->toBe([])
            ->and($readers("owner_door_open\\('dorodi\\.sample_reset'"))->toHaveCount(29)
            ->and($readers("owner_door_open\\('dorodi\\.permission_seed'"))->toBe(['role_permissions_adm_guard']);
    });
});

describe('the sessions of the others', function (): void {
    it('show the small account nothing of what they ask', function (): void {
        $name = SmallAccount::make();
        $member = fn (): bool => (bool) DB::scalar("SELECT pg_has_role('pg_read_all_stats', 'USAGE') OR pg_has_role('pg_monitor', 'USAGE')");

        expect(small25_withDoor($name, null, $member))->toBeFalse();
    });

    it('are only counted for it, and only for it', function (): void {
        $name = SmallAccount::make();
        DB::statement('CREATE ROLE small25_nobody NOLOGIN');
        $count = fn (): int => (int) DB::scalar('SELECT writers_now()');

        // This very test has written, so there is one at least.
        expect(small25_withDoor($name, null, $count))->toBeGreaterThanOrEqual(1);
        DB::statement('GRANT USAGE ON SCHEMA public TO small25_nobody');
        schemaRefuses(fn () => small25_withDoor('small25_nobody', null, $count), 'permission denied for function writers_now');
    });

    it('are not read past that function by the copy of the night', function (): void {
        expect(file_get_contents((string) (new ReflectionClass(QuietMoment::class))->getFileName()))->not->toContain('pg_stat_activity');
    });

    it('and no function works with the rights of the owner but these two, which nobody else can call', function (): void {
        $open = DB::select("SELECT p.proname AS name, has_function_privilege('public', p.oid, 'EXECUTE') AS everybody FROM pg_proc p WHERE ".SMALL25_OWN.' AND p.prosecdef ORDER BY 1');

        expect(array_column($open, 'everybody', 'name'))->toBe(['role_permissions_health_guard' => false, 'writers_now' => false]);
    });
});

describe('the tables that only the seeders and the migrations change', function (): void {
    it('can be read by the small account and not written', function (string $table): void {
        $name = SmallAccount::make();
        $rights = DB::selectOne("SELECT has_table_privilege(?, ?, 'SELECT') AS reads, has_any_column_privilege(?, ?, 'INSERT, UPDATE') OR has_table_privilege(?, ?, 'DELETE, TRUNCATE') AS writes",
            [$name, $table, $name, $table, $name, $table]);

        expect($rights->reads)->toBeTrue()->and($rights->writes)->toBeFalse();
        schemaRefuses(fn () => small25_withDoor($name, null, fn () => DB::table($table)->delete()), "permission denied for table {$table}");
    })->with(fn (): array => RuntimeAccount::SEED_ONLY);

    it('are these, and every other table stays open for the work of the day', function (): void {
        $name = SmallAccount::make();
        $shut = DB::select("SELECT c.relname FROM pg_class c WHERE c.relnamespace = 'public'::regnamespace AND c.relkind IN ('r', 'p') AND NOT c.relispartition
            AND NOT has_table_privilege(?, c.oid, 'INSERT') ORDER BY 1", [$name]);

        expect(RuntimeAccount::SEED_ONLY)->toBe(['ai_vendors', 'intake_form_templates', 'migrations', 'observation_types', 'permissions', 'setting_definitions'])
            ->and(array_column($shut, 'relname'))->toBe(RuntimeAccount::SEED_ONLY);
    });

    it('and a role that may see no health data still gets a right from the small account, and no health right', function (): void {
        (new PermissionCatalogueSeeder)->run();
        $editor = (string) DB::table('roles')->where('code', 'CE')->value('id');
        $missing = fn (bool $health): string => (string) DB::table('permissions')->where('touches_health_data', $health)
            ->whereNotIn('id', DB::table('role_permissions')->where('role_id', $editor)->select('permission_id'))->value('id');
        [$plain, $health] = [$missing(false), $missing(true)];
        $name = SmallAccount::make();
        $grant = fn (string $right): Closure => fn (): bool => DB::table('role_permissions')->insert(['role_id' => $editor, 'permission_id' => $right]);

        schemaAccepts(fn () => small25_withDoor($name, null, $grant($plain)));
        schemaRefuses(fn () => small25_withDoor($name, null, $grant($health)), 'may hold no permission that touches health data');
    });
});

it('holds every table whose rights it changes, so that the database does not tidy one up at that moment', function (): void {
    // The tidying holds the table and waits for the rights, a test that says ANALYZE waits for the table: a deadlock, met on 2 January 2027.
    $name = SmallAccount::make();

    $free = DB::select("SELECT c.relname FROM pg_class c WHERE c.relnamespace = 'public'::regnamespace AND c.relkind IN ('r', 'p')
        AND has_table_privilege(?, c.oid, 'SELECT') AND NOT EXISTS (SELECT 1 FROM pg_locks l WHERE l.relation = c.oid AND l.pid = pg_backend_pid()
            AND l.granted AND l.mode = 'ShareUpdateExclusiveLock')", [$name]);

    expect(array_column($free, 'relname'))->toBe([]);
});

it('goes back and comes again', function (): void {
    $state = fn (): array => DB::select('SELECT p.oid::regprocedure::text AS name, p.prosrc, p.proconfig, p.prosecdef, p.proacl FROM pg_proc p WHERE '.SMALL25_OWN.' ORDER BY 1');
    $now = $state();
    DatabaseHardening::off();

    expect(DB::table('pg_proc')->whereRaw("prosrc ~ 'owner_door_open'")->count())->toBe(0)
        ->and(DB::table('pg_proc')->whereIn('proname', ['owner_door_open', 'writers_now'])->count())->toBe(0);
    DatabaseHardening::on();
    expect($state())->toEqual($now);
});
