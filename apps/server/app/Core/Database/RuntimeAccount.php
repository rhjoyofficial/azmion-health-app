<?php

declare(strict_types=1);

namespace App\Core\Database;

use Illuminate\Support\Facades\DB;

/**
 * What the account of the app on a server may do beyond, or less than, reading and writing rows (infra/server/postgres/runtime-account.sql gives
 * it those for every table, because it is made before the first one).
 *
 * The name of the account stands in no migration: it is whoever else than the owner was given the right to write into `settings`. On a PC and in
 * the tests the app is the owner itself, and nothing happens here.
 *
 * A new table that only a seeder changes: into SEED_ONLY, and its migration calls settle() again. The seeders run as the owner (release.md, A7).
 */
final class RuntimeAccount
{
    /** Changed by seeders and migrations alone. The app reads them; what the office changes is never in here. */
    public const array SEED_ONLY = ['ai_vendors', 'intake_form_templates', 'migrations', 'observation_types', 'permissions', 'setting_definitions'];

    public static function settle(): void
    {
        foreach (self::names() as $name) {
            DB::statement('REVOKE INSERT, UPDATE, DELETE ON '.implode(', ', self::SEED_ONLY)." FROM {$name}");
            DB::statement("GRANT EXECUTE ON FUNCTION writers_now() TO {$name}");
        }
    }

    public static function unsettle(): void
    {
        foreach (self::names() as $name) {
            DB::statement('GRANT INSERT, UPDATE, DELETE ON '.implode(', ', self::SEED_ONLY)." TO {$name}");
            DB::statement("REVOKE EXECUTE ON FUNCTION writers_now() FROM {$name}");
        }
    }

    /** @return list<string> as they are written in SQL */
    private static function names(): array
    {
        return array_column(DB::select("SELECT DISTINCT a.grantee::regrole::text AS name FROM pg_class c CROSS JOIN LATERAL aclexplode(c.relacl) a
            WHERE c.oid = 'public.settings'::regclass AND a.privilege_type = 'INSERT' AND a.grantee NOT IN (0, c.relowner)"), 'name');
    }
}
