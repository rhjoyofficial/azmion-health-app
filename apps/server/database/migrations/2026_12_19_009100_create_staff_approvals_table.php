<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * staff_approvals (WP-09 security review 19 Dec, departure FIX-1): the real second admin approval of a guarded change
 * to an admin account. The first admin's request writes a pending row and changes nothing; a second admin, from their
 * own session with their own fresh step-up, approves it (the change runs in the same transaction) or refuses it.
 *
 * - action: the guarded change. `staff_phone_change` (plan-WP-09 decision 54) carries the new number encrypted in
 *   new_phone_enc; `second_step_reset` (plan-WP-07 decision 16) carries none.
 * - payload_hash binds the exact change (32 bytes): the new number's blind index, or a SHA-256 of the action and the
 *   target for a reset. The approval runs only when the change it is asked for has this hash.
 * - One pending request per account and action (partial UNIQUE); a request past expires_at is set `expired` before a
 *   new one is written and whenever someone tries to decide it.
 * - Who decided: nobody while pending or expired; the requester for a cancel; another admin, never the requester and
 *   never the target, for an approval or a refusal (CHECKs). A decided row never changes again, and the change it is
 *   about never changes at all (trigger); no row is ever deleted (the audit trail points at it).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff_approvals', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->text('action');
            $table->foreignUuid('target_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('requested_by')->constrained('users')->restrictOnDelete();
            $table->binary('payload_hash');
            $table->text('new_phone_enc')->nullable();
            $table->text('reason');
            $table->text('status')->default('pending');
            $table->timestampTz('expires_at', 6);
            $table->foreignUuid('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('decided_at', 6)->nullable();
            $table->timestampsTz(6);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE staff_approvals
                ALTER COLUMN created_at SET NOT NULL, ALTER COLUMN created_at SET DEFAULT now(),
                ALTER COLUMN updated_at SET NOT NULL, ALTER COLUMN updated_at SET DEFAULT now(),
                ADD CONSTRAINT staff_approvals_action_check CHECK (action IN ('staff_phone_change', 'second_step_reset')),
                ADD CONSTRAINT staff_approvals_status_check CHECK (status IN ('pending', 'approved', 'refused', 'expired', 'cancelled')),
                ADD CONSTRAINT staff_approvals_payload_hash_check CHECK (octet_length(payload_hash) = 32),
                ADD CONSTRAINT staff_approvals_phone_check CHECK ((action = 'staff_phone_change') = (new_phone_enc IS NOT NULL)),
                ADD CONSTRAINT staff_approvals_reason_check CHECK (reason = btrim(reason) AND char_length(reason) BETWEEN 1 AND 500),
                ADD CONSTRAINT staff_approvals_not_own_check CHECK (requested_by <> target_user_id),
                ADD CONSTRAINT staff_approvals_expires_check CHECK (expires_at > created_at),
                ADD CONSTRAINT staff_approvals_decision_check CHECK (
                    (status IN ('pending', 'expired') AND decided_by IS NULL AND (status = 'expired') = (decided_at IS NOT NULL))
                    OR (status = 'cancelled' AND decided_by IS NOT NULL AND decided_by = requested_by AND decided_at IS NOT NULL)
                    OR (status IN ('approved', 'refused') AND decided_by IS NOT NULL AND decided_at IS NOT NULL
                        AND decided_by <> requested_by AND decided_by <> target_user_id));

            -- One open request per account and action; the list of open requests, newest first.
            CREATE UNIQUE INDEX staff_approvals_one_pending_unique ON staff_approvals (target_user_id, action) WHERE status = 'pending';
            CREATE INDEX staff_approvals_pending_index ON staff_approvals (created_at DESC) WHERE status = 'pending';
            CREATE INDEX staff_approvals_target_user_id_index ON staff_approvals (target_user_id, created_at DESC);
            CREATE INDEX staff_approvals_requested_by_index ON staff_approvals (requested_by);
            CREATE INDEX staff_approvals_decided_by_index ON staff_approvals (decided_by);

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

            CREATE TRIGGER staff_approvals_guard BEFORE UPDATE OR DELETE ON staff_approvals
                FOR EACH ROW EXECUTE FUNCTION staff_approvals_guard();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_approvals');
        DB::unprepared('DROP FUNCTION IF EXISTS staff_approvals_guard()');
    }
};
