<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * M03 duty roster (spec/02 section 4, FR-DOC-05, A17): duty shifts and their members.
 * Overlap guard (RT-27): a doctor may not join a shift whose time overlaps one of their 'held' or 'booked' slots.
 * Built as a NOT DEFERRABLE constraint trigger (the spec's word): it runs at the end of each statement, inside
 * every transaction, tests included. Never make it DEFERRABLE INITIALLY DEFERRED: RefreshDatabase never commits,
 * so a deferred check would never run in a test (CLAUDE.md).
 * The same check runs when a shift's times move, because that changes the members' shift time too.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('duty_shifts', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->text('kind');
            $table->foreignUuid('speciality_id')->nullable()->index()->constrained('specialities')->restrictOnDelete();
            $table->timestampTz('starts_at', 6);
            $table->timestampTz('ends_at', 6);
            $table->text('rate_setting_key');
            $table->text('status');
            $table->foreignUuid('created_by')->index()->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));

            // Q: current active shift.
            $table->index(['status', 'starts_at']);
        });

        Schema::create('duty_shift_members', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('duty_shift_id')->constrained('duty_shifts')->cascadeOnDelete();
            $table->foreignUuid('doctor_id')->index()->constrained('doctors')->restrictOnDelete();
            $table->text('role');
            $table->text('availability');
            $table->timestampTz('checked_in_at', 6)->nullable();
            $table->timestampTz('checked_out_at', 6)->nullable();
            // Fair rotation.
            $table->timestampTz('last_assigned_at', 6)->nullable();
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));

            $table->unique(['duty_shift_id', 'doctor_id']);
            // Q: first free duty doctor, FOR UPDATE SKIP LOCKED (FR-BKG-03).
            $table->index(['duty_shift_id', 'availability', 'last_assigned_at']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE duty_shifts
                ADD CONSTRAINT duty_shifts_kind_check CHECK (kind IN ('instant_gp','speciality','chat_review')),
                ADD CONSTRAINT duty_shifts_times_check CHECK (ends_at > starts_at),
                ADD CONSTRAINT duty_shifts_status_check CHECK (status IN ('planned','active','closed'));

            ALTER TABLE duty_shift_members
                ADD CONSTRAINT duty_shift_members_role_check CHECK (role IN ('duty_doctor','supervisor')),
                ADD CONSTRAINT duty_shift_members_availability_check CHECK (availability IN ('off','available','busy','away'));
            -- One supervisor per shift.
            CREATE UNIQUE INDEX duty_shift_members_one_supervisor_unique ON duty_shift_members (duty_shift_id)
                WHERE role = 'supervisor';

            -- Refuses when the doctor has a 'held' or 'booked' slot overlapping the shift window.
            -- The doctor's live slots in the window are locked FOR SHARE first: a hold that is in flight in
            -- another transaction is then waited for, and the check that follows sees its committed status.
            CREATE OR REPLACE FUNCTION duty_shift_overlap_refuse(p_doctor_id uuid, p_starts_at timestamptz, p_ends_at timestamptz)
            RETURNS void
            LANGUAGE plpgsql AS $$
            DECLARE
                window_range tstzrange := tstzrange(p_starts_at, p_ends_at, '[)');
                clash_id uuid;
            BEGIN
                PERFORM 1 FROM slots
                    WHERE doctor_id = p_doctor_id AND during && window_range AND status <> 'void'
                    FOR SHARE;

                SELECT id INTO clash_id FROM slots
                    WHERE doctor_id = p_doctor_id AND during && window_range AND status IN ('held','booked')
                    LIMIT 1;
                IF clash_id IS NOT NULL THEN
                    RAISE EXCEPTION 'duty shift overlaps held or booked slot % of doctor %', clash_id, p_doctor_id
                        USING ERRCODE = 'check_violation';
                END IF;
            END;
            $$;

            CREATE OR REPLACE FUNCTION duty_shift_members_overlap_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                shift record;
            BEGIN
                SELECT starts_at, ends_at INTO shift FROM duty_shifts WHERE id = NEW.duty_shift_id;
                PERFORM duty_shift_overlap_refuse(NEW.doctor_id, shift.starts_at, shift.ends_at);
                RETURN NULL;
            END;
            $$;
            CREATE CONSTRAINT TRIGGER duty_shift_members_overlap_guard
                AFTER INSERT OR UPDATE OF duty_shift_id, doctor_id ON duty_shift_members
                NOT DEFERRABLE
                FOR EACH ROW EXECUTE FUNCTION duty_shift_members_overlap_guard();

            CREATE OR REPLACE FUNCTION duty_shifts_overlap_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                member record;
            BEGIN
                FOR member IN SELECT doctor_id FROM duty_shift_members WHERE duty_shift_id = NEW.id LOOP
                    PERFORM duty_shift_overlap_refuse(member.doctor_id, NEW.starts_at, NEW.ends_at);
                END LOOP;
                RETURN NULL;
            END;
            $$;
            CREATE CONSTRAINT TRIGGER duty_shifts_overlap_guard
                AFTER UPDATE OF starts_at, ends_at ON duty_shifts
                NOT DEFERRABLE
                FOR EACH ROW EXECUTE FUNCTION duty_shifts_overlap_guard();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('duty_shift_members');
        Schema::dropIfExists('duty_shifts');
        DB::unprepared(<<<'SQL'
            DROP FUNCTION IF EXISTS duty_shift_members_overlap_guard();
            DROP FUNCTION IF EXISTS duty_shifts_overlap_guard();
            DROP FUNCTION IF EXISTS duty_shift_overlap_refuse(uuid, timestamptz, timestamptz);
            SQL);
    }
};
