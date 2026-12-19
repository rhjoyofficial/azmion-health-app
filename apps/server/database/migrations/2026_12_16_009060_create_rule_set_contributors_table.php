<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * rule_set_contributors (plan-WP-09 decision 15, RT-14; security review HIGH of 19 Dec, group C DEPARTURE C-16): who
 * wrote a version. RuleSetService adds a row for the creator and for every user who adds, changes, removes, reorders
 * or loads entries or submits the version, in the same transaction as that change; outside sample mode none of them
 * may publish it. The audit log is never read for this.
 *
 * - One row per version and user, with the first thing that user did and when.
 * - The list only grows: no UPDATE, and no DELETE while the version exists (a deleted draft takes its rows along).
 * - rule_sets_contributor_guard: outside sample mode a version goes active only when neither its reviewer nor its
 *   publisher is a contributor. It runs inside the publishing UPDATE, after the set's row lock; contributors are
 *   added only while the set is a draft (or by the submit that ends the draft), so the list is complete by then.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rule_set_contributors', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('rule_set_id')->constrained('rule_sets')->cascadeOnDelete();
            $table->foreignUuid('user_id')->index()->constrained('users')->restrictOnDelete();
            $table->text('first_action');
            $table->timestampTz('first_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->unique(['rule_set_id', 'user_id']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE rule_set_contributors ADD CONSTRAINT rule_set_contributors_first_action_check CHECK (first_action IN
                ('created', 'entry_added', 'entry_changed', 'entry_removed', 'entries_reordered', 'entries_imported', 'submitted'));

            CREATE OR REPLACE FUNCTION rule_set_contributors_append_only() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' AND NOT EXISTS (SELECT 1 FROM rule_sets WHERE id = OLD.rule_set_id) THEN
                    RETURN OLD; -- the version itself was deleted (a draft): its list goes with it
                END IF;
                RAISE EXCEPTION 'rule_set_contributors_append_only: who wrote rule set % is never changed or removed', OLD.rule_set_id
                    USING ERRCODE = 'restrict_violation';
            END;
            $$;

            CREATE TRIGGER rule_set_contributors_append_only BEFORE UPDATE OR DELETE ON rule_set_contributors
                FOR EACH ROW EXECUTE FUNCTION rule_set_contributors_append_only();

            CREATE OR REPLACE FUNCTION rule_sets_contributor_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF EXISTS (SELECT 1 FROM rule_set_contributors
                            WHERE rule_set_id = NEW.id AND user_id IN (NEW.published_by, NEW.reviewed_by)) THEN
                    RAISE EXCEPTION 'rule_sets_contributor_guard: rule set % is published or reviewed by someone who wrote it', NEW.id
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER rule_sets_contributor_guard BEFORE UPDATE OF status ON rule_sets
                FOR EACH ROW WHEN (NEW.status = 'active' AND OLD.status <> 'active' AND NOT NEW.sample_mode)
                EXECUTE FUNCTION rule_sets_contributor_guard();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS rule_sets_contributor_guard ON rule_sets;
            DROP FUNCTION IF EXISTS rule_sets_contributor_guard();
            DROP TABLE IF EXISTS rule_set_contributors;
            DROP FUNCTION IF EXISTS rule_set_contributors_append_only();
            SQL);
    }
};
