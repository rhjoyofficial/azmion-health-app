<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Hardening of the database, 2 of 4. Thirty guards let something through while a session has a setting on: `sample_reset` (the rows of sample
 * people, sample:reset) and `permission_seed` (the rights of the admin role, the seeder). Any session can set it, so for somebody with the
 * account of the app these were open doors. Now they ask owner_door_open(), which opens only for an account that owns the table.
 *
 * It asks twice, for the account that signed in as well: when a deletion runs on into another table (ON DELETE CASCADE), the database does that
 * part as the owner of the table, whoever began it.
 *
 * The doors the app needs every day stay as they are, because the app itself goes through them: person_erase, doctor_erase, doctor_left and the
 * *_retention ones. Known rest: who holds the account of the app can open those too. What they let through is written in each guard (the
 * retention ones ask for the age of the row and for a legal hold, the erasing ones for the one person or doctor that is named, and for the state of that doctor).
 */
return new class extends Migration
{
    private const string SAMPLE = "coalesce(current_setting('dorodi.sample_reset', true), '') = 'on'";

    /** The guards that are no trigger have no table of their own: this one is asked about. */
    private const array TABLES = ['doctors_is_sample_reset' => 'doctors', 'incident_may_go' => 'incidents', 'support_case_may_go' => 'support_threads'];

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION owner_door_open(p_door text, p_table oid) RETURNS boolean
            LANGUAGE plpgsql STABLE SET search_path = pg_catalog, public, pg_temp AS $$
            BEGIN
                IF coalesce(current_setting(p_door, true), '') <> 'on' THEN
                    RETURN false;
                END IF;
                RETURN EXISTS (SELECT 1 FROM pg_class c WHERE c.oid = p_table
                    AND pg_has_role(current_user, c.relowner, 'USAGE') AND pg_has_role(session_user, c.relowner, 'USAGE'));
            END;
            $$;
            SQL);

        $this->replace(fn (string $name): array => $this->words($name));
    }

    public function down(): void
    {
        $this->replace(fn (string $name): array => array_flip($this->words($name)));
        DB::statement('DROP FUNCTION owner_door_open(text, oid)');
    }

    /** @return array<string, string> the old words of this function => the new ones */
    private function words(string $name): array
    {
        $table = isset(self::TABLES[$name]) ? "'public.".self::TABLES[$name]."'::regclass" : 'TG_RELID';

        return [
            self::SAMPLE => "owner_door_open('dorodi.sample_reset', {$table})",
            "coalesce(current_setting('dorodi.permission_seed', true), '') <> 'on'" => "NOT owner_door_open('dorodi.permission_seed', {$table})",
        ];
    }

    /** @param  Closure(string): array<string, string>  $words */
    private function replace(Closure $words): void
    {
        $functions = DB::select("SELECT proname AS name, pg_get_functiondef(oid) AS text FROM pg_proc
            WHERE pronamespace = 'public'::regnamespace AND prokind = 'f' AND proname <> 'owner_door_open' AND prosrc ~ '\\.(sample_reset|permission_seed)'");
        foreach ($functions as $function) {
            $text = strtr($function->text, $words($function->name));
            if ($text === $function->text) {
                throw new RuntimeException("{$function->name} asks for its door in other words than the others: change it by hand");
            }
            DB::connection()->getPdo()->exec($text);
        }
    }
};
