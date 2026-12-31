<?php

declare(strict_types=1);

use App\Core\Database\RowVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * The notes of a consult the office closed for its doctor (plan-WP-19 decision 9): `closed_unsigned_at` says so. Nobody signed them, so
 * nobody signs, changes or deletes them later, and every reader can say "not signed by the doctor". A note never has both ends.
 *
 * The page of the notes sends the version it knows with every save (App\Core\Http\ETag), so the row version is guarded too.
 *
 * The way back refuses while such a note exists: without the column it would look like one that is still open.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE consult_notes ADD COLUMN closed_unsigned_at timestamptz(6) NULL;
            ALTER TABLE consult_notes ADD CONSTRAINT consult_notes_one_end_check CHECK (closed_unsigned_at IS NULL OR signed_at IS NULL);
            SQL);
        DB::unprepared(self::guard(withClosing: true));
        RowVersion::guard('consult_notes');
    }

    public function down(): void
    {
        if (DB::table('consult_notes')->whereNotNull('closed_unsigned_at')->exists()) {
            throw new RuntimeException('there are notes of consults that were closed without a signature: they would look open again');
        }
        RowVersion::unguard('consult_notes');
        DB::unprepared(self::guard(withClosing: false));
        DB::unprepared('ALTER TABLE consult_notes DROP CONSTRAINT consult_notes_one_end_check; ALTER TABLE consult_notes DROP COLUMN closed_unsigned_at;');
    }

    /**
     * The guard of 2026_12_14_001300, with the three lines about the closing or as it was.
     *
     * @return literal-string
     */
    private static function guard(bool $withClosing): string
    {
        $born = $withClosing ? ' OR NEW.closed_unsigned_at IS NOT NULL' : '';
        $closed = $withClosing ? <<<'SQL'
                IF OLD.closed_unsigned_at IS NOT NULL THEN
                    IF TG_OP = 'DELETE' OR to_jsonb(NEW) - 'updated_at' IS DISTINCT FROM to_jsonb(OLD) - 'updated_at' THEN
                        RAISE EXCEPTION 'consult note %: its consult was closed without a signature; it stays as it is', OLD.id
                            USING ERRCODE = 'restrict_violation';
                    END IF;
                    RETURN NEW;
                END IF;
            SQL : '';

        return <<<SQL
            CREATE OR REPLACE FUNCTION consult_notes_guard() RETURNS trigger
            LANGUAGE plpgsql AS \$\$
            BEGIN
                IF TG_OP = 'TRUNCATE' THEN
                    RAISE EXCEPTION 'consult_notes: TRUNCATE refused (a signed note is a medical record)'
                        USING ERRCODE = 'restrict_violation';
                END IF;
                IF TG_OP = 'INSERT' THEN
                    IF NEW.signed_at IS NOT NULL OR NEW.signed_by_doctor_id IS NOT NULL{$born} THEN
                        RAISE EXCEPTION 'consult note %: a note is created unsigned and signed by an update', NEW.id
                            USING ERRCODE = 'restrict_violation';
                    END IF;
                    RETURN NEW;
                END IF;
            {$closed}
                IF TG_OP = 'DELETE' THEN
                    IF OLD.signed_at IS NOT NULL THEN
                        RAISE EXCEPTION 'consult note %: a signed note is never deleted', OLD.id
                            USING ERRCODE = 'restrict_violation';
                    END IF;
                    RETURN OLD;
                END IF;
                IF OLD.signed_at IS NOT NULL THEN
                    IF to_jsonb(NEW) - 'updated_at' IS DISTINCT FROM to_jsonb(OLD) - 'updated_at' THEN
                        RAISE EXCEPTION 'consult note %: a signed note never changes (an amendment is the next version)', OLD.id
                            USING ERRCODE = 'restrict_violation';
                    END IF;
                    RETURN NEW;
                END IF;
                IF NEW.consult_id IS DISTINCT FROM OLD.consult_id OR NEW.version_no IS DISTINCT FROM OLD.version_no THEN
                    RAISE EXCEPTION 'consult note %: consult_id and version_no never change', OLD.id
                        USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN NEW;
            END;
            \$\$;
            SQL;
    }
};
