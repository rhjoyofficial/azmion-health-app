<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * CMS publish at a time and immutable versions (plan-WP-09 decisions 40 and 41).
 *
 * - cms_entries.scheduled_version_id with scheduled_for, both or neither; the version must be one of the same entry
 *   (composite FK over cms_entry_versions (id, entry_id), the WP-05 pattern). The reader serves the scheduled
 *   version from its minute; PromoteScheduledCms only folds it in later.
 * - A version never changes (a published page can never change under its readers), and a version an entry
 *   publishes or schedules is never deleted. Deleting an ENTRY still takes its versions (ON DELETE CASCADE: the
 *   entry row is gone before the guard looks, so the guard lets the cascade through).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE cms_entries
                ADD COLUMN scheduled_version_id uuid NULL,
                ADD COLUMN scheduled_for timestamptz(6) NULL,
                ADD CONSTRAINT cms_entries_schedule_pair_check CHECK ((scheduled_version_id IS NULL) = (scheduled_for IS NULL)),
                ADD CONSTRAINT cms_entries_scheduled_version_foreign FOREIGN KEY (scheduled_version_id, id)
                    REFERENCES cms_entry_versions (id, entry_id);

            -- Q: the promote job's due schedules; the FK lookup of a version delete.
            CREATE INDEX cms_entries_scheduled_for_index ON cms_entries (scheduled_for) WHERE scheduled_for IS NOT NULL;
            CREATE INDEX cms_entries_scheduled_version_id_index ON cms_entries (scheduled_version_id) WHERE scheduled_version_id IS NOT NULL;

            CREATE OR REPLACE FUNCTION cms_entry_versions_frozen() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'cms_entry_versions_frozen: version % never changes; save a new version', OLD.id
                    USING ERRCODE = 'restrict_violation';
            END;
            $$;

            CREATE TRIGGER cms_entry_versions_frozen BEFORE UPDATE ON cms_entry_versions
                FOR EACH ROW EXECUTE FUNCTION cms_entry_versions_frozen();

            CREATE OR REPLACE FUNCTION cms_entry_versions_delete_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF EXISTS (SELECT 1 FROM cms_entries
                            WHERE id = OLD.entry_id AND (published_version_id = OLD.id OR scheduled_version_id = OLD.id)) THEN
                    RAISE EXCEPTION 'cms_entry_versions_delete_guard: version % is published or scheduled; unpublish first', OLD.id
                        USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN OLD;
            END;
            $$;

            CREATE TRIGGER cms_entry_versions_delete_guard BEFORE DELETE ON cms_entry_versions
                FOR EACH ROW EXECUTE FUNCTION cms_entry_versions_delete_guard();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS cms_entry_versions_delete_guard ON cms_entry_versions;
            DROP FUNCTION IF EXISTS cms_entry_versions_delete_guard();
            DROP TRIGGER IF EXISTS cms_entry_versions_frozen ON cms_entry_versions;
            DROP FUNCTION IF EXISTS cms_entry_versions_frozen();
            -- A due schedule is folded in first, so no live version is lost with the columns.
            UPDATE cms_entries SET published_version_id = scheduled_version_id, published_at = scheduled_for, status = 'published'
             WHERE scheduled_for IS NOT NULL AND scheduled_for <= now();
            DROP INDEX IF EXISTS cms_entries_scheduled_version_id_index;
            DROP INDEX IF EXISTS cms_entries_scheduled_for_index;
            ALTER TABLE cms_entries
                DROP CONSTRAINT IF EXISTS cms_entries_scheduled_version_foreign,
                DROP CONSTRAINT IF EXISTS cms_entries_schedule_pair_check,
                DROP COLUMN IF EXISTS scheduled_for,
                DROP COLUMN IF EXISTS scheduled_version_id;
            SQL);
    }
};
