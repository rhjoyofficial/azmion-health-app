<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * staff_approvals, a third action (the owner's decision B, 21 Dec 2026; verifier round 2, P2): a roles save that adds
 * ADM, or a role holding foundation.roles.manage, waits for a second admin whenever another usable admin exists.
 *
 * - action `staff_roles_admin_grant`: the request carries the WHOLE requested set in role_codes (text[]), so the
 *   approver sees exactly what they approve; payload_hash binds the action, the account, the roles version the
 *   requester saw and the codes (StaffApprovals::rolesGrantPayload). It carries no number.
 * - role_codes is set for that action only: 1 to 30 role codes (a capital letter, then capitals or digits, 2 to 8
 *   characters), no NULL element.
 * - The guard function keeps the request set once, role_codes included.
 *
 * 009100 is not edited: this migration replaces the action CHECK and the guard function, and down() gives both their
 * 009100 form back. A role grant request is never deleted, so down() refuses while one exists.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE staff_approvals ADD COLUMN role_codes text[];
            ALTER TABLE staff_approvals DROP CONSTRAINT staff_approvals_action_check;
            ALTER TABLE staff_approvals
                ADD CONSTRAINT staff_approvals_action_check
                    CHECK (action IN ('staff_phone_change', 'second_step_reset', 'staff_roles_admin_grant')),
                ADD CONSTRAINT staff_approvals_role_codes_check CHECK (
                    (action = 'staff_roles_admin_grant') = (role_codes IS NOT NULL)
                    AND (role_codes IS NULL OR (
                        cardinality(role_codes) BETWEEN 1 AND 30
                        AND array_position(role_codes, NULL) IS NULL
                        AND cardinality(string_to_array(array_to_string(role_codes, ','), ',')) = cardinality(role_codes)
                        AND array_to_string(role_codes, ',') ~ '^[A-Z][A-Z0-9]{1,7}(,[A-Z][A-Z0-9]{1,7})*$')));

            CREATE OR REPLACE FUNCTION staff_approvals_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'staff_approvals_guard: an approval request is never deleted'
                        USING ERRCODE = 'check_violation';
                END IF;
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
            $$;
            SQL);
    }

    public function down(): void
    {
        // A request row is never deleted (the guard), and 009100 knows only two actions: nothing but a rebuild removes it.
        if (DB::table('staff_approvals')->where('action', 'staff_roles_admin_grant')->exists()) {
            throw new RuntimeException('staff_approvals holds a role grant request (staff_roles_admin_grant), which 009100 does not know, and no request row is ever deleted: rebuild a local database with `php artisan migrate:fresh --seed` instead.');
        }

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION staff_approvals_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'staff_approvals_guard: an approval request is never deleted'
                        USING ERRCODE = 'check_violation';
                END IF;
                IF OLD.status <> 'pending' THEN
                    RAISE EXCEPTION 'staff_approvals_guard: request % is % and never changes again', OLD.id, OLD.status
                        USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.action IS DISTINCT FROM OLD.action OR NEW.target_user_id IS DISTINCT FROM OLD.target_user_id
                    OR NEW.requested_by IS DISTINCT FROM OLD.requested_by OR NEW.payload_hash IS DISTINCT FROM OLD.payload_hash
                    OR NEW.new_phone_enc IS DISTINCT FROM OLD.new_phone_enc OR NEW.reason IS DISTINCT FROM OLD.reason
                    OR NEW.expires_at IS DISTINCT FROM OLD.expires_at OR NEW.created_at IS DISTINCT FROM OLD.created_at THEN
                    RAISE EXCEPTION 'staff_approvals_guard: the change request % is set once', OLD.id
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;

            ALTER TABLE staff_approvals DROP CONSTRAINT staff_approvals_role_codes_check;
            ALTER TABLE staff_approvals DROP CONSTRAINT staff_approvals_action_check;
            ALTER TABLE staff_approvals
                ADD CONSTRAINT staff_approvals_action_check CHECK (action IN ('staff_phone_change', 'second_step_reset'));
            ALTER TABLE staff_approvals DROP COLUMN role_codes;
            SQL);
    }
};
