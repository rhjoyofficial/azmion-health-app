<?php

declare(strict_types=1);

use App\Core\Database\RowVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * M04 the form and the voice note before a consult (plan-WP-12 "Database first", decisions 24 and 27).
 *
 * - One published template per speciality, the one for every speciality included (NULLS NOT DISTINCT). A published template
 *   is frozen, as a consent text is: an answer stays next to the question that was asked. A template goes from draft to
 *   published to retired, never back, and only a draft can be deleted.
 * - intake_forms carries a row version: of two tabs that save at once the second is told (App\Core\Database\RowVersion).
 * - One voice note per booking; a new recording takes the place of the old one. The UNIQUE serves the foreign key too.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->stopOn(
            "SELECT t.id FROM intake_form_templates t WHERE t.status = 'published' AND EXISTS (SELECT 1 FROM intake_form_templates o
              WHERE o.status = 'published' AND o.id <> t.id AND o.speciality_id IS NOT DISTINCT FROM t.speciality_id) ORDER BY t.id",
            'two templates of one speciality are published',
        );
        $this->stopOn(
            'SELECT n.id FROM voice_notes n WHERE EXISTS (SELECT 1 FROM voice_notes o WHERE o.booking_id = n.booking_id AND o.id <> n.id) ORDER BY n.id',
            'a booking has two voice notes',
        );

        DB::unprepared(<<<'SQL'
            CREATE UNIQUE INDEX intake_form_templates_one_published_unique ON intake_form_templates (speciality_id)
                NULLS NOT DISTINCT WHERE status = 'published';

            CREATE OR REPLACE FUNCTION intake_form_templates_freeze_published() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    IF NEW.status = 'retired' THEN
                        RAISE EXCEPTION 'intake template % cannot be stored as retired; publish it first', NEW.id
                            USING ERRCODE = 'restrict_violation';
                    END IF;
                    RETURN NEW;
                END IF;
                IF TG_OP = 'DELETE' THEN
                    IF OLD.status <> 'draft' THEN
                        RAISE EXCEPTION 'intake template % is % and cannot be deleted', OLD.id, OLD.status
                            USING ERRCODE = 'restrict_violation';
                    END IF;
                    RETURN OLD;
                END IF;
                IF OLD.status <> 'draft' AND (NEW.id, NEW.speciality_id, NEW.version, NEW.questions)
                    IS DISTINCT FROM (OLD.id, OLD.speciality_id, OLD.version, OLD.questions) THEN
                    RAISE EXCEPTION 'intake template % is %: its questions are frozen; publish a new version', OLD.id, OLD.status
                        USING ERRCODE = 'restrict_violation';
                END IF;
                IF NEW.status IS DISTINCT FROM OLD.status AND NOT (
                    (OLD.status = 'draft' AND NEW.status = 'published') OR (OLD.status = 'published' AND NEW.status = 'retired')) THEN
                    RAISE EXCEPTION 'intake template % cannot go from % to %', OLD.id, OLD.status, NEW.status
                        USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER intake_form_templates_freeze_published BEFORE INSERT OR UPDATE OR DELETE ON intake_form_templates
                FOR EACH ROW EXECUTE FUNCTION intake_form_templates_freeze_published();

            ALTER TABLE voice_notes ADD CONSTRAINT voice_notes_booking_id_unique UNIQUE (booking_id);
            DROP INDEX voice_notes_booking_id_index;
            SQL);

        RowVersion::guard('intake_forms');
    }

    public function down(): void
    {
        RowVersion::unguard('intake_forms');
        DB::unprepared(<<<'SQL'
            CREATE INDEX voice_notes_booking_id_index ON voice_notes (booking_id);
            ALTER TABLE voice_notes DROP CONSTRAINT voice_notes_booking_id_unique;
            DROP TRIGGER intake_form_templates_freeze_published ON intake_form_templates;
            DROP FUNCTION intake_form_templates_freeze_published();
            DROP INDEX intake_form_templates_one_published_unique;
            SQL);
    }

    /** Stops the migration, naming the rows it cannot bring into the rule: it never guesses which one to keep. */
    private function stopOn(string $sql, string $why): void
    {
        $ids = array_column(DB::select($sql), 'id');
        if ($ids !== []) {
            throw new RuntimeException(sprintf('2026_12_24_012010 stops: %s. %d row(s): %s. On a local database run migrate:fresh.', $why, count($ids), implode(', ', $ids)));
        }
    }
};
