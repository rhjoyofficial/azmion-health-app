<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Settings (spec/02 M11, spec/08 sections 0 and 1, FR-ADM-02): the shape of each setting, its value per scope,
 * and the append-only history. SettingsService is the only writer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('setting_definitions', function (Blueprint $table): void {
            $table->text('key')->primary();
            $table->text('group');
            $table->text('type');
            $table->jsonb('default_value');
            $table->jsonb('min_value')->nullable();
            $table->jsonb('max_value')->nullable();
            $table->jsonb('allowed')->nullable();
            $table->text('edit_permission');
            $table->text('takes_effect');
            $table->boolean('is_sensitive');
            $table->text('description_en');
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
        });

        // text[] has no Blueprint type. int_list is in spec/08's type list (vault.share_window_presets), so it is allowed here too.
        DB::statement(<<<'SQL'
            ALTER TABLE setting_definitions
                ADD COLUMN scope_types text[] NOT NULL,
                ADD CONSTRAINT setting_definitions_type_check CHECK (type IN
                    ('bool','int','money_taka','bp','text','text_list','int_list','enum','json','file','duration')),
                ADD CONSTRAINT setting_definitions_takes_effect_check CHECK (takes_effect IN ('now','new_records')),
                ADD CONSTRAINT setting_definitions_scope_types_check CHECK (
                    cardinality(scope_types) > 0
                    AND scope_types <@ ARRAY['global','speciality','doctor','area','role']::text[])
            SQL);

        Schema::create('settings', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->text('key');
            $table->text('scope_type');
            $table->uuid('scope_id')->nullable();
            $table->jsonb('value');
            $table->integer('version');
            $table->foreignUuid('updated_by')->index()->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));

            $table->foreign('key')->references('key')->on('setting_definitions')->restrictOnDelete();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE settings
                ADD CONSTRAINT settings_scope_type_check CHECK (scope_type IN ('global','speciality','doctor','area','role')),
                ADD CONSTRAINT settings_scope_id_check CHECK ((scope_type = 'global') = (scope_id IS NULL)),
                ADD CONSTRAINT settings_version_check CHECK (version > 0),
                ADD CONSTRAINT settings_key_scope_unique UNIQUE NULLS NOT DISTINCT (key, scope_type, scope_id)
            SQL);

        Schema::create('setting_changes', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->text('key');
            $table->text('scope_type');
            $table->uuid('scope_id')->nullable();
            $table->jsonb('old_value')->nullable();
            $table->jsonb('new_value');
            $table->integer('version');
            $table->foreignUuid('changed_by')->index()->constrained('users')->restrictOnDelete();
            $table->text('reason')->nullable();
            $table->timestampTz('effective_from', 6);
            $table->timestampTz('changed_at', 6);
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
        });

        DB::statement(<<<'SQL'
            ALTER TABLE setting_changes
                ADD CONSTRAINT setting_changes_scope_type_check CHECK (scope_type IN ('global','speciality','doctor','area','role')),
                ADD CONSTRAINT setting_changes_scope_id_check CHECK ((scope_type = 'global') = (scope_id IS NULL)),
                ADD CONSTRAINT setting_changes_version_check CHECK (version > 0)
            SQL);

        // Q: the value in force for a key in one scope at a moment (SettingsService reads this, newest first).
        DB::statement('CREATE INDEX setting_changes_in_force_index ON setting_changes (key, scope_type, scope_id, effective_from DESC, version DESC)');
        // Q: change history of one key, newest first (admin screen).
        DB::statement('CREATE INDEX setting_changes_key_changed_at_index ON setting_changes (key, changed_at DESC)');

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER setting_changes_append_only BEFORE UPDATE OR DELETE ON setting_changes
                FOR EACH ROW EXECUTE FUNCTION core_refuse_change();
            CREATE TRIGGER setting_changes_no_truncate BEFORE TRUNCATE ON setting_changes
                FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();

            -- Money and bp values are checked again by the database (spec/02 settings, spec/08 section 5):
            -- whole numbers, never negative, bp at most 10000. TG_ARGV[0] names the value column of the table.
            CREATE OR REPLACE FUNCTION core_settings_money_check() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                setting_type text;
                v jsonb := to_jsonb(NEW) -> TG_ARGV[0];
            BEGIN
                SELECT type INTO setting_type FROM setting_definitions WHERE key = NEW.key;
                IF setting_type IN ('money_taka', 'bp') THEN
                    IF jsonb_typeof(v) <> 'number'
                        OR v::numeric <> trunc(v::numeric)
                        OR v::numeric < 0
                        OR (setting_type = 'bp' AND v::numeric > 10000) THEN
                        RAISE EXCEPTION 'setting %: % value % refused (whole number, at least 0, bp at most 10000)',
                            NEW.key, setting_type, v USING ERRCODE = 'check_violation';
                    END IF;
                END IF;
                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER settings_money_check BEFORE INSERT OR UPDATE ON settings
                FOR EACH ROW EXECUTE FUNCTION core_settings_money_check('value');
            CREATE TRIGGER setting_changes_money_check BEFORE INSERT ON setting_changes
                FOR EACH ROW EXECUTE FUNCTION core_settings_money_check('new_value');
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('setting_changes');
        Schema::dropIfExists('settings');
        DB::unprepared('DROP FUNCTION IF EXISTS core_settings_money_check()');
        Schema::dropIfExists('setting_definitions');
    }
};
