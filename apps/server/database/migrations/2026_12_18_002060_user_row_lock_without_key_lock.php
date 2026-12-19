<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * The user row lock of the two-step backstop without the key lock (plan-WP-07 B-R4M1, verifier round 4 R4-M1).
 *
 * foundation_lock_user_row() (migration 002040) is the trigger function behind a_user_lock_user_two_factor and
 * a_user_lock_user_roles: before a row of those tables changes it takes the user row lock with a no-op UPDATE, so a
 * disable and a role grant on one login serialise, also at REPEATABLE READ (R17). Its UPDATE was `SET id = id`. That
 * names the key column, and PostgreSQL then takes the FULL row lock, which stops every foreign-key check against that
 * user (FOR KEY SHARE) until the transaction ends: every write of a row that references the user waits, and a path
 * that already holds another row the holder needs closes a deadlock. SecondStepLock::lockUser() had the same form.
 *
 * `SET updated_at = updated_at` is still an UPDATE of the user row (one holder at a time, a new row version, the
 * REPEATABLE READ failure of a late waiter), but of a column that is no key: the lock is FOR NO KEY UPDATE and
 * foreign-key checks pass. Only the function body changes; the triggers, their names and their order stay.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(self::lockFunction('updated_at = updated_at'));
    }

    public function down(): void
    {
        DB::unprepared(self::lockFunction('id = id'));
    }

    /**
     * @param  literal-string  $noop
     * @return literal-string
     */
    private static function lockFunction(string $noop): string
    {
        return <<<SQL
            CREATE OR REPLACE FUNCTION foundation_lock_user_row() RETURNS trigger
            LANGUAGE plpgsql AS \$\$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    UPDATE users SET {$noop} WHERE id = OLD.user_id;
                    RETURN OLD;
                END IF;
                IF TG_OP = 'UPDATE' AND NEW.user_id IS DISTINCT FROM OLD.user_id THEN
                    UPDATE users SET {$noop} WHERE id = OLD.user_id;
                END IF;
                UPDATE users SET {$noop} WHERE id = NEW.user_id;
                RETURN NEW;
            END;
            \$\$;
            SQL;
    }
};
