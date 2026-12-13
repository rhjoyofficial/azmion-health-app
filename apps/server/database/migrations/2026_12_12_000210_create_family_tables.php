<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * M02 families and caregivers (spec/02 section 3, FR-ACC-03, FR-ACC-04, FR-ACC-16): family_groups, family_members,
 * caregiver_links.
 *
 * Last-adult rule (lead decision G12, plan-WP-03 decision 4): a group may never be left with active dependants and
 * no active adult or holder. Spec/02 words it as "BEFORE UPDATE OF left_at"; the guard here checks the state AFTER
 * any insert, update or delete of a member row, so it also covers deleting the adult row, changing its member_role
 * and moving it to another group. It is a constraint trigger, DEFERRABLE INITIALLY IMMEDIATE: it fires at the end
 * of each statement (so normal tests see it), and an Action that reshuffles a family in steps may defer it to
 * commit with SET CONSTRAINTS. It touches the group row (a no-op UPDATE; a non-key update does not block FK checks),
 * so two adults leaving at the same moment cannot both pass: at READ COMMITTED the second waits and then sees the
 * first one's leave; at REPEATABLE READ or SERIALIZABLE the second gets a serialization error (a lock alone would
 * not do that: verifier round 1 proved both leaves committing). The LeaveFamily Action also checks it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('family_groups', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->text('name');
            $table->foreignUuid('holder_user_id')->index()->constrained('users')->restrictOnDelete();
            $table->smallInteger('max_members_snapshot');
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
        });

        Schema::create('family_members', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('family_group_id')->constrained('family_groups')->cascadeOnDelete();
            $table->foreignUuid('person_id')->index()->constrained('persons')->restrictOnDelete();
            $table->text('member_role');
            $table->text('relationship')->nullable();
            $table->boolean('can_manage_dependants');
            $table->timestampTz('joined_at', 6);
            $table->timestampTz('left_at', 6)->nullable();
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
        });

        Schema::create('caregiver_links', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('person_id')->index()->constrained('persons')->restrictOnDelete();
            $table->foreignUuid('caregiver_user_id')->constrained('users')->restrictOnDelete();
            $table->text('status');
            $table->text('invite_code_hash')->nullable();
            $table->foreignUuid('invited_by')->index()->constrained('users')->restrictOnDelete();
            $table->timestampTz('accepted_at', 6)->nullable();
            $table->timestampTz('revoked_at', 6)->nullable();
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE family_groups
                ADD CONSTRAINT family_groups_max_members_snapshot_check CHECK (max_members_snapshot > 0);

            ALTER TABLE family_members
                ADD CONSTRAINT family_members_member_role_check CHECK (member_role IN ('holder','adult','dependant')),
                ADD CONSTRAINT family_members_dependant_manage_check CHECK (member_role <> 'dependant' OR can_manage_dependants = false);
            -- One active membership per person and group. Q: family list (active members of a group).
            CREATE UNIQUE INDEX family_members_active_unique ON family_members (family_group_id, person_id) WHERE left_at IS NULL;
            -- A dependant belongs to exactly one group; an adult may be active in several (FR-ACC-16, RT-30).
            CREATE UNIQUE INDEX family_members_dependant_unique ON family_members (person_id)
                WHERE left_at IS NULL AND member_role = 'dependant';

            CREATE OR REPLACE FUNCTION family_members_last_adult_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                group_ids uuid[];
                group_id uuid;
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    group_ids := ARRAY[NEW.family_group_id];
                ELSIF TG_OP = 'DELETE' THEN
                    group_ids := ARRAY[OLD.family_group_id];
                ELSE
                    group_ids := ARRAY[OLD.family_group_id, NEW.family_group_id];
                END IF;

                FOREACH group_id IN ARRAY group_ids LOOP
                    -- Serialise member changes of one group. A real (no-op) UPDATE, not only a lock: at REPEATABLE
                    -- READ a concurrent change of the same group then raises a serialization error.
                    UPDATE family_groups SET updated_at = updated_at WHERE id = group_id;
                    IF EXISTS (SELECT 1 FROM family_members
                               WHERE family_group_id = group_id AND left_at IS NULL AND member_role = 'dependant')
                       AND NOT EXISTS (SELECT 1 FROM family_members
                               WHERE family_group_id = group_id AND left_at IS NULL AND member_role IN ('holder','adult')) THEN
                        RAISE EXCEPTION 'family group % would keep active dependants with no active adult (last-adult rule)', group_id
                            USING ERRCODE = 'check_violation';
                    END IF;
                END LOOP;

                RETURN NULL;
            END;
            $$;
            CREATE CONSTRAINT TRIGGER family_members_last_adult_guard
                AFTER INSERT OR UPDATE OR DELETE ON family_members
                DEFERRABLE INITIALLY IMMEDIATE
                FOR EACH ROW EXECUTE FUNCTION family_members_last_adult_guard();

            ALTER TABLE caregiver_links
                ADD CONSTRAINT caregiver_links_status_check CHECK (status IN ('invited','active','revoked','expired'));
            CREATE UNIQUE INDEX caregiver_links_open_unique ON caregiver_links (person_id, caregiver_user_id)
                WHERE status IN ('invited','active');
            -- Q: "people I care for" list.
            CREATE INDEX caregiver_links_caregiver_active_index ON caregiver_links (caregiver_user_id) WHERE status = 'active';
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('caregiver_links');
        Schema::dropIfExists('family_members');
        Schema::dropIfExists('family_groups');
        DB::unprepared('DROP FUNCTION IF EXISTS family_members_last_adult_guard();');
    }
};
