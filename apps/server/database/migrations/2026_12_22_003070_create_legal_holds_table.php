<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * plan-WP-08 decision 34 (spec/03 9.1): a legal hold on a person or on one consult stops every destruction of that
 * person's data (erasure, the own-account merge, the evidence purge, the export prune). Exactly one subject; a reason
 * of at least 20 characters; released once, with who, when and why, and otherwise never changed or deleted.
 *
 * A hold insert makes the no-op UPDATE of the person row that EraseAccount takes first (for a consult hold, the row
 * of the consult's person), in a trigger so raw SQL is covered too: a hold placed while an erasure runs either waits
 * or makes the erasure refuse. The lock is `SET updated_at = updated_at` (no key lock, binding note 1), which the
 * row-version trigger of persons leaves alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE legal_holds (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                person_id uuid NULL REFERENCES persons (id) ON DELETE RESTRICT,
                consult_id uuid NULL REFERENCES consults (id) ON DELETE RESTRICT,
                reason text NOT NULL,
                placed_by uuid NOT NULL REFERENCES users (id) ON DELETE RESTRICT,
                placed_at timestamptz(6) NOT NULL DEFAULT now(),
                released_by uuid NULL REFERENCES users (id) ON DELETE RESTRICT,
                released_at timestamptz(6) NULL,
                release_reason text NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT legal_holds_subject_check CHECK (num_nonnulls(person_id, consult_id) = 1),
                CONSTRAINT legal_holds_reason_check CHECK (char_length(reason) >= 20),
                CONSTRAINT legal_holds_released_by_check CHECK ((released_at IS NULL) = (released_by IS NULL)),
                CONSTRAINT legal_holds_release_reason_check CHECK ((released_at IS NULL) = (release_reason IS NULL))
            );
            -- Q: LegalHolds::blocks() (live holds of a person, and of the consults of a person).
            CREATE INDEX legal_holds_person_live_index ON legal_holds (person_id) WHERE released_at IS NULL;
            CREATE INDEX legal_holds_consult_live_index ON legal_holds (consult_id) WHERE released_at IS NULL;
            CREATE INDEX legal_holds_person_id_index ON legal_holds (person_id);
            CREATE INDEX legal_holds_consult_id_index ON legal_holds (consult_id);
            CREATE INDEX legal_holds_placed_by_index ON legal_holds (placed_by);
            CREATE INDEX legal_holds_released_by_index ON legal_holds (released_by);

            CREATE OR REPLACE FUNCTION legal_holds_release_once() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'legal hold % cannot be deleted; release it (legal_holds_release_once)', OLD.id
                        USING ERRCODE = 'restrict_violation';
                END IF;
                IF OLD.released_at IS NOT NULL THEN
                    RAISE EXCEPTION 'legal hold % is released and cannot change (legal_holds_release_once)', OLD.id
                        USING ERRCODE = 'restrict_violation';
                END IF;
                IF (to_jsonb(NEW) - ARRAY['released_by','released_at','release_reason','updated_at'])
                   IS DISTINCT FROM (to_jsonb(OLD) - ARRAY['released_by','released_at','release_reason','updated_at']) THEN
                    RAISE EXCEPTION 'legal hold %: only the release may be written (legal_holds_release_once)', OLD.id
                        USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER legal_holds_release_once BEFORE UPDATE OR DELETE ON legal_holds
                FOR EACH ROW EXECUTE FUNCTION legal_holds_release_once();

            CREATE OR REPLACE FUNCTION legal_holds_lock_person() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                UPDATE persons SET updated_at = updated_at
                WHERE id = coalesce(NEW.person_id, (SELECT c.person_id FROM consults c WHERE c.id = NEW.consult_id));
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER legal_holds_lock_person BEFORE INSERT ON legal_holds
                FOR EACH ROW EXECUTE FUNCTION legal_holds_lock_person();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TABLE IF EXISTS legal_holds;
            DROP FUNCTION IF EXISTS legal_holds_lock_person();
            DROP FUNCTION IF EXISTS legal_holds_release_once();
            SQL);
    }
};
