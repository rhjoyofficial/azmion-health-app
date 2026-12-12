<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Versioned rule data (spec/02 M11 rule_sets, spec/08 section 3, FR-ADM-03, lead RT-14).
 * The entry tables (medicine_rules, danger_signs, critical_value_rules, helplines, hospitals) come with their modules.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rule_sets', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->text('kind');
            $table->integer('version_no');
            $table->text('status');
            $table->text('title');
            $table->text('change_note');
            $table->foreignUuid('created_by')->index()->constrained('users')->restrictOnDelete();
            $table->foreignUuid('reviewed_by')->nullable()->index()->constrained('users')->restrictOnDelete();
            $table->foreignUuid('published_by')->nullable()->index()->constrained('users')->restrictOnDelete();
            $table->timestampTz('published_at', 6)->nullable();
            $table->uuid('copied_from_id')->nullable()->index();
            $table->boolean('sample_mode');
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));

            $table->unique(['kind', 'version_no']);
        });

        // A self reference must wait for the primary key, which Laravel adds after the table.
        Schema::table('rule_sets', function (Blueprint $table): void {
            $table->foreign('copied_from_id')->references('id')->on('rule_sets')->restrictOnDelete();
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE rule_sets
                ADD CONSTRAINT rule_sets_kind_check CHECK (kind IN
                    ('medicine_rules','danger_signs','critical_values','helplines','hospitals')),
                ADD CONSTRAINT rule_sets_status_check CHECK (status IN ('draft','in_review','active','retired')),
                ADD CONSTRAINT rule_sets_version_no_check CHECK (version_no > 0),
                -- A published version always says who published it and when.
                ADD CONSTRAINT rule_sets_published_check CHECK (
                    status NOT IN ('active','retired') OR (published_by IS NOT NULL AND published_at IS NOT NULL)),
                -- Lead RT-14: one person may write and publish ONLY in sample mode, and the version says so.
                -- "published_by IS NOT NULL" is spelled out: a NULL comparison would let the check pass.
                ADD CONSTRAINT rule_sets_two_people_check CHECK (
                    status NOT IN ('active','retired')
                    OR sample_mode
                    OR (reviewed_by IS NOT NULL AND published_by IS NOT NULL
                        AND reviewed_by <> created_by AND published_by <> created_by));

            -- Exactly one active version per kind.
            CREATE UNIQUE INDEX rule_sets_one_active_per_kind ON rule_sets (kind) WHERE status = 'active';

            -- Published versions are history that records point at (spec/08 section 3.2): an active version may
            -- only be retired, a retired one never changes, and only a draft may be deleted.
            CREATE OR REPLACE FUNCTION core_rule_sets_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    IF OLD.status <> 'draft' THEN
                        RAISE EXCEPTION 'rule set %: a % version is never deleted', OLD.id, OLD.status
                            USING ERRCODE = 'restrict_violation';
                    END IF;
                    RETURN OLD;
                END IF;

                IF OLD.status = 'retired'
                    OR (OLD.status = 'active'
                        AND (NEW.status <> 'retired'
                            OR (to_jsonb(NEW) - 'status' - 'updated_at') <> (to_jsonb(OLD) - 'status' - 'updated_at'))) THEN
                    RAISE EXCEPTION 'rule set %: a published version is frozen (only active to retired is allowed)', OLD.id
                        USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER rule_sets_guard BEFORE UPDATE OR DELETE ON rule_sets
                FOR EACH ROW EXECUTE FUNCTION core_rule_sets_guard();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('rule_sets');
        DB::unprepared('DROP FUNCTION IF EXISTS core_rule_sets_guard()');
    }
};
