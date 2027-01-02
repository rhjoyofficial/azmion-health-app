<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * plan-WP-25 decision 8: the number that was asked for in a staff phone change is no longer needed once it was decided, and it goes when
 * the member of staff is erased. The body of 009110 with that one way out: a decided request may lose its number, and nothing else of it
 * changes. An open one keeps it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE staff_approvals DROP CONSTRAINT staff_approvals_phone_check,
                ADD CONSTRAINT staff_approvals_phone_check CHECK (
                    (new_phone_enc IS NULL OR action = 'staff_phone_change')
                    AND (new_phone_enc IS NOT NULL OR action <> 'staff_phone_change' OR status <> 'pending'));
            SQL);
        $this->guard("IF OLD.status <> 'pending' AND NEW.new_phone_enc IS NULL AND (to_jsonb(NEW) - 'new_phone_enc') = (to_jsonb(OLD) - 'new_phone_enc') THEN
                    RETURN NEW;
                END IF;");
    }

    /** Stops while a number was emptied: the old rule wants one, and it is gone. */
    public function down(): void
    {
        if (DB::table('staff_approvals')->where('action', 'staff_phone_change')->whereNull('new_phone_enc')->exists()) {
            throw new RuntimeException('025006: the number of a decided request was erased, and the rule before this migration wants one in every row.');
        }
        $this->guard('');
        DB::unprepared("ALTER TABLE staff_approvals DROP CONSTRAINT staff_approvals_phone_check,
            ADD CONSTRAINT staff_approvals_phone_check CHECK ((action = 'staff_phone_change') = (new_phone_enc IS NOT NULL))");
    }

    /** @param  literal-string  $first  what is let through before the rules */
    private function guard(string $first): void
    {
        DB::unprepared(<<<SQL
            CREATE OR REPLACE FUNCTION staff_approvals_guard() RETURNS trigger
            LANGUAGE plpgsql AS \$\$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'staff_approvals_guard: an approval request is never deleted'
                        USING ERRCODE = 'check_violation';
                END IF;
                {$first}
                IF OLD.status <> 'pending' THEN
                    RAISE EXCEPTION 'staff_approvals_guard: request % is % and never changes again', OLD.id, OLD.status
                        USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.action IS DISTINCT FROM OLD.action OR NEW.target_user_id IS DISTINCT FROM OLD.target_user_id
                    OR NEW.requested_by IS DISTINCT FROM OLD.requested_by OR NEW.payload_hash IS DISTINCT FROM OLD.payload_hash
                    OR NEW.new_phone_enc IS DISTINCT FROM OLD.new_phone_enc OR NEW.role_codes IS DISTINCT FROM OLD.role_codes
                    OR NEW.reason IS DISTINCT FROM OLD.reason
                    OR NEW.expires_at IS DISTINCT FROM OLD.expires_at OR NEW.created_at IS DISTINCT FROM OLD.created_at THEN
                    RAISE EXCEPTION 'staff_approvals_guard: the change request % is set once', OLD.id
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            \$\$;
            SQL);
    }
};
