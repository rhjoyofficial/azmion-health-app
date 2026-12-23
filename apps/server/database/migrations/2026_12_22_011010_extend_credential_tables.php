<?php

declare(strict_types=1);

use App\Core\Database\RowVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\ConsoleOutput;

/*
 * M03 credentials (plan-WP-11 decisions 13, 15, 16, 17, 21, 24).
 *
 * - doctor_document_types: the admin's list of document types, in place of the fixed list of a CHECK. The three codes
 *   the program itself names (bmdc_registration, nid, specialist_certificate) are held by CHECKs where a change would
 *   break a rule: the registration stays required, the NID number is never stored. No type is ever deleted and no code
 *   ever changes: those CHECKs look for the code. A type goes out of use with is_active.
 * - doctor_credentials: end not before issue, a registration is verified only with its end date, one live registration
 *   and one live NID per doctor, one waiting renewal per credential, and a renewal of the same doctor and type (a
 *   three-column FK, not a trigger). A verified one names who checked it and when, a rejected one says why.
 * - doctor_credential_files: the pages of one credential, page 1 first; page_count is the number of sheets of a PDF. An
 *   old credential whose file cannot be a page is named in the terminal, it is not a reason to stop.
 * - doctor_credentials_bookable_down: the database keeps doctors.credentials_valid_until equal to the end date of the
 *   verified registration, and takes bookability away when there is none. It never gives it.
 * - doctor_approval_reviews_not_self: nobody reviews their own application, also not with a second account on the same
 *   phone number.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->stopOn(
            "SELECT id FROM doctor_credentials WHERE type = 'bmdc_registration' AND status = 'verified' AND expires_on IS NULL ORDER BY id",
            'a verified BMDC registration has no end date',
        );
        $this->stopOn(
            'SELECT id FROM doctor_credentials WHERE expires_on < issued_on ORDER BY id',
            'a credential ends before it was issued',
        );
        $this->stopOn(
            "SELECT id FROM doctor_credentials WHERE type = 'nid' AND number IS NOT NULL ORDER BY id",
            'an NID number is stored',
        );
        $this->stopOn(
            "SELECT id FROM (SELECT id, count(*) OVER (PARTITION BY doctor_id, type) AS live FROM doctor_credentials
                WHERE status = 'verified' AND type IN ('bmdc_registration','nid')) c WHERE live > 1 ORDER BY id",
            'a doctor has two verified registrations or two verified NIDs',
        );
        $this->stopOn(
            'SELECT c.id FROM doctor_credentials c JOIN doctor_credentials old ON old.id = c.replaces_id
              WHERE (c.doctor_id, c.type) IS DISTINCT FROM (old.doctor_id, old.type) ORDER BY c.id',
            'a renewal replaces a credential of another doctor or type',
        );
        $this->stopOn(
            'SELECT id FROM doctor_credentials WHERE replaces_id = id ORDER BY id',
            'a credential replaces itself',
        );
        $this->stopOn(
            "SELECT replaces_id AS id FROM doctor_credentials WHERE status = 'pending' AND replaces_id IS NOT NULL
              GROUP BY replaces_id HAVING count(*) > 1 ORDER BY replaces_id",
            'a credential has two renewals waiting',
        );
        $this->stopOn(
            "SELECT id FROM doctor_credentials WHERE status = 'verified' AND (verified_by IS NULL OR verified_at IS NULL) ORDER BY id",
            'a verified credential does not say who checked it and when',
        );
        $this->stopOn(
            "SELECT id FROM doctor_credentials WHERE status = 'rejected' AND coalesce(check_note, '') !~ '\S' ORDER BY id",
            'a rejected credential has no reason',
        );
        $this->stopOn(
            'SELECT id FROM doctor_credentials WHERE NOT isfinite(expires_on) ORDER BY id',
            'a credential ends at no real day',
        );

        Schema::create('doctor_document_types', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            // Made once from the English name and never changed: credentials store it.
            $table->text('code')->unique();
            $table->text('name_bn');
            $table->text('name_en');
            $table->boolean('is_required');
            $table->text('required_when')->default('always');
            $table->rawColumn('accepts', 'text[]');
            $table->boolean('has_number')->default(false);
            $table->boolean('has_expiry')->default(false);
            $table->integer('sort');
            $table->boolean('is_active')->default(true);
            $table->boolean('is_system')->default(false);
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE doctor_document_types
                ADD CONSTRAINT doctor_document_types_code_check CHECK (code ~ '^[a-z0-9]+([_-][a-z0-9]+)*$'),
                ADD CONSTRAINT doctor_document_types_required_when_check CHECK (required_when IN ('always','non_gp_speciality')),
                ADD CONSTRAINT doctor_document_types_accepts_check CHECK (
                    cardinality(accepts) > 0 AND accepts <@ ARRAY['image/jpeg','image/png','application/pdf']::text[]),
                -- No doctor is approved without a registration: this row cannot be loosened.
                ADD CONSTRAINT doctor_document_types_registration_check CHECK (
                    code <> 'bmdc_registration' OR (is_required AND required_when = 'always' AND is_active AND has_expiry)),
                ADD CONSTRAINT doctor_document_types_names_check CHECK (name_bn ~ '\S' AND name_en ~ '\S'),
                -- The NID number is never asked for and never stored (minimum data).
                ADD CONSTRAINT doctor_document_types_nid_number_check CHECK (code <> 'nid' OR NOT has_number);

            INSERT INTO doctor_document_types
                (code, name_bn, name_en, is_required, required_when, accepts, has_number, has_expiry, sort, is_system) VALUES
                ('bmdc_registration', 'বিএমডিসি নিবন্ধন সনদ', 'BMDC registration', true, 'always',
                    '{image/jpeg,image/png,application/pdf}', true, true, 1, true),
                ('degree_certificate', 'ডিগ্রির সনদ', 'Degree certificate', true, 'always',
                    '{image/jpeg,image/png,application/pdf}', false, false, 2, false),
                ('nid', 'জাতীয় পরিচয়পত্র', 'National ID card', true, 'always',
                    '{image/jpeg,image/png,application/pdf}', false, false, 3, false),
                ('specialist_certificate', 'বিশেষজ্ঞ সনদ', 'Specialist certificate', true, 'non_gp_speciality',
                    '{image/jpeg,image/png,application/pdf}', false, false, 4, false),
                ('background', 'কাজের অভিজ্ঞতাসহ জীবনবৃত্তান্ত', 'CV with work history', true, 'always',
                    '{image/jpeg,image/png,application/pdf}', false, false, 5, false),
                ('other', 'অন্যান্য কাগজ', 'Other document', false, 'always',
                    '{image/jpeg,image/png,application/pdf}', false, false, 6, false);

            CREATE OR REPLACE FUNCTION doctor_document_types_code_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'document type %: its code never changes and it is never deleted (%)', OLD.code, TG_OP
                    USING ERRCODE = 'restrict_violation';
            END;
            $$;
            CREATE TRIGGER doctor_document_types_code_guard BEFORE UPDATE OF code ON doctor_document_types
                FOR EACH ROW WHEN (NEW.code <> OLD.code) EXECUTE FUNCTION doctor_document_types_code_guard();
            CREATE TRIGGER doctor_document_types_no_delete BEFORE DELETE ON doctor_document_types
                FOR EACH ROW EXECUTE FUNCTION doctor_document_types_code_guard();

            -- The type list replaces the CHECK list; the column keeps its name and its values.
            ALTER TABLE doctor_credentials DROP CONSTRAINT doctor_credentials_type_check;
            ALTER TABLE doctor_credentials DROP CONSTRAINT doctor_credentials_replaces_id_foreign;
            ALTER TABLE doctor_credentials
                ADD COLUMN warned_at timestamptz(6) NULL,
                ADD CONSTRAINT doctor_credentials_type_foreign FOREIGN KEY (type)
                    REFERENCES doctor_document_types (code) ON UPDATE RESTRICT ON DELETE RESTRICT,
                ADD CONSTRAINT doctor_credentials_dates_check CHECK (
                    expires_on IS NULL OR issued_on IS NULL OR expires_on >= issued_on),
                ADD CONSTRAINT doctor_credentials_nid_number_check CHECK (type <> 'nid' OR number IS NULL),
                ADD CONSTRAINT doctor_credentials_registration_expiry_check CHECK (
                    type <> 'bmdc_registration' OR status <> 'verified' OR expires_on IS NOT NULL),
                -- "For ever" is no end date: the expiry job would never see it.
                ADD CONSTRAINT doctor_credentials_expires_on_check CHECK (isfinite(expires_on)),
                ADD CONSTRAINT doctor_credentials_verified_by_check CHECK (
                    status <> 'verified' OR (verified_by IS NOT NULL AND verified_at IS NOT NULL)),
                ADD CONSTRAINT doctor_credentials_rejected_note_check CHECK (
                    status <> 'rejected' OR coalesce(check_note, '') ~ '\S'),
                ADD CONSTRAINT doctor_credentials_replaces_other_check CHECK (replaces_id <> id),
                ADD CONSTRAINT doctor_credentials_id_doctor_type_unique UNIQUE (id, doctor_id, type);
            -- A renewal replaces a credential of the same doctor and the same type.
            ALTER TABLE doctor_credentials
                ADD CONSTRAINT doctor_credentials_replaces_id_foreign FOREIGN KEY (replaces_id, doctor_id, type)
                    REFERENCES doctor_credentials (id, doctor_id, type) ON DELETE RESTRICT;
            -- Serves the type foreign key: is this document type in use?
            CREATE INDEX doctor_credentials_type_index ON doctor_credentials (type);
            -- One live registration and one live NID per doctor; degrees may be several.
            CREATE UNIQUE INDEX doctor_credentials_one_verified_unique ON doctor_credentials (doctor_id, type)
                WHERE status = 'verified' AND type IN ('bmdc_registration','nid');
            CREATE UNIQUE INDEX doctor_credentials_one_pending_renewal_unique ON doctor_credentials (replaces_id)
                WHERE status = 'pending';
            -- Q: documents and renewals waiting for a reviewer, oldest first.
            CREATE INDEX doctor_credentials_pending_index ON doctor_credentials (created_at) WHERE status = 'pending';
            -- A TRUNCATE fires no row trigger, so the doctors would stay bookable without a registration.
            CREATE TRIGGER doctor_credentials_no_truncate BEFORE TRUNCATE ON doctor_credentials
                FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();
            SQL);

        Schema::create('doctor_credential_files', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('credential_id')->constrained('doctor_credentials')->cascadeOnDelete();
            $table->foreignUuid('file_id')->unique()->constrained('files')->restrictOnDelete();
            $table->smallInteger('sort');
            // Sheets of a PDF, counted at the upload; NULL for a picture and for what was never counted.
            $table->smallInteger('page_count')->nullable();
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));

            // The pages in order (also serves the credential_id foreign key).
            $table->unique(['credential_id', 'sort']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE doctor_credential_files
                ADD CONSTRAINT doctor_credential_files_sort_check CHECK (sort BETWEEN 1 AND 4),
                ADD CONSTRAINT doctor_credential_files_page_count_check CHECK (page_count > 0);
            -- Page 1 of what is stored already, only where it really is a picture in the vault.
            INSERT INTO doctor_credential_files (credential_id, file_id, sort)
                SELECT DISTINCT ON (c.file_id) c.id, c.file_id, 1
                  FROM doctor_credentials c JOIN files f ON f.id = c.file_id
                 WHERE f.bucket = 'vault' AND f.mime IN ('image/jpeg','image/png')
                 ORDER BY c.file_id, c.created_at, c.id;

            -- Every write that can change "which registration is verified, until when": the doctor's copy follows, and
            -- with no verified registration the doctor stops being bookable in the same statement.
            CREATE OR REPLACE FUNCTION doctor_credentials_bookable_down() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                touched uuid[] := '{}';
                one_doctor uuid;
                valid_until date;
            BEGIN
                IF TG_OP <> 'DELETE' THEN
                    IF NEW.type = 'bmdc_registration' THEN
                        touched := array_append(touched, NEW.doctor_id);
                    END IF;
                END IF;
                IF TG_OP <> 'INSERT' THEN
                    IF OLD.type = 'bmdc_registration' THEN
                        touched := array_append(touched, OLD.doctor_id);
                    END IF;
                END IF;
                FOR one_doctor IN SELECT DISTINCT t FROM unnest(touched) AS t ORDER BY t LOOP
                    -- A real write before the read: two transactions that change this doctor's registrations meet here,
                    -- at every isolation level. It changes nothing, so the doctor's row version stays.
                    UPDATE doctors SET updated_at = updated_at WHERE id = one_doctor;
                    SELECT max(expires_on) INTO valid_until FROM doctor_credentials
                        WHERE doctor_id = one_doctor AND type = 'bmdc_registration' AND status = 'verified';
                    UPDATE doctors
                       SET credentials_valid_until = valid_until, is_bookable = is_bookable AND valid_until IS NOT NULL
                     WHERE id = one_doctor
                       AND (credentials_valid_until IS DISTINCT FROM valid_until OR (is_bookable AND valid_until IS NULL));
                END LOOP;
                RETURN NULL;
            END;
            $$;
            CREATE TRIGGER doctor_credentials_bookable_down
                AFTER INSERT OR DELETE OR UPDATE OF status, type, doctor_id, expires_on ON doctor_credentials
                FOR EACH ROW EXECUTE FUNCTION doctor_credentials_bookable_down();

            CREATE OR REPLACE FUNCTION doctor_approval_reviews_not_self() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF EXISTS (
                    SELECT 1 FROM doctors d
                      JOIN users applicant ON applicant.id = d.user_id
                      JOIN users reviewer ON reviewer.id = NEW.reviewer_id
                     WHERE d.id = NEW.doctor_id
                       AND (applicant.id = reviewer.id OR applicant.phone_hash = reviewer.phone_hash)
                ) THEN
                    RAISE EXCEPTION 'a doctor cannot review their own application (doctor %)', NEW.doctor_id
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER doctor_approval_reviews_not_self BEFORE INSERT ON doctor_approval_reviews
                FOR EACH ROW EXECUTE FUNCTION doctor_approval_reviews_not_self();
            SQL);

        $this->nameThoseWithoutPage();

        RowVersion::guard('doctor_document_types');
        RowVersion::guard('doctor_credentials');
    }

    public function down(): void
    {
        $this->stopOn(
            "SELECT id FROM doctor_credentials
              WHERE type NOT IN ('bmdc_registration','degree_certificate','nid','specialist_certificate','other') ORDER BY id",
            'a credential has a document type the older schema does not know',
        );

        RowVersion::unguard('doctor_credentials');

        DB::unprepared(<<<'SQL'
            DROP TRIGGER doctor_approval_reviews_not_self ON doctor_approval_reviews;
            DROP FUNCTION doctor_approval_reviews_not_self();
            DROP TRIGGER doctor_credentials_bookable_down ON doctor_credentials;
            DROP FUNCTION doctor_credentials_bookable_down();

            DROP TABLE doctor_credential_files;

            DROP TRIGGER doctor_credentials_no_truncate ON doctor_credentials;
            DROP INDEX doctor_credentials_one_verified_unique, doctor_credentials_one_pending_renewal_unique,
                doctor_credentials_pending_index, doctor_credentials_type_index;
            ALTER TABLE doctor_credentials DROP CONSTRAINT doctor_credentials_replaces_id_foreign;
            ALTER TABLE doctor_credentials
                DROP CONSTRAINT doctor_credentials_type_foreign,
                DROP CONSTRAINT doctor_credentials_dates_check,
                DROP CONSTRAINT doctor_credentials_nid_number_check,
                DROP CONSTRAINT doctor_credentials_registration_expiry_check,
                DROP CONSTRAINT doctor_credentials_expires_on_check,
                DROP CONSTRAINT doctor_credentials_verified_by_check,
                DROP CONSTRAINT doctor_credentials_rejected_note_check,
                DROP CONSTRAINT doctor_credentials_replaces_other_check,
                DROP CONSTRAINT doctor_credentials_id_doctor_type_unique,
                DROP COLUMN warned_at,
                ADD CONSTRAINT doctor_credentials_type_check CHECK (type IN
                    ('bmdc_registration','degree_certificate','nid','specialist_certificate','other')),
                ADD CONSTRAINT doctor_credentials_replaces_id_foreign FOREIGN KEY (replaces_id)
                    REFERENCES doctor_credentials (id) ON DELETE RESTRICT;

            DROP TABLE doctor_document_types;
            DROP FUNCTION doctor_document_types_code_guard();
            SQL);
    }

    /** The credentials whose file did not become page 1: a reviewer sees no page there, the file itself stays. */
    private function nameThoseWithoutPage(): void
    {
        $ids = array_column(DB::select(
            'SELECT c.id FROM doctor_credentials c
              WHERE NOT EXISTS (SELECT 1 FROM doctor_credential_files p WHERE p.credential_id = c.id) ORDER BY c.id',
        ), 'id');
        if ($ids !== []) {
            app(ConsoleOutput::class)->writeln(OutputFormatter::escape(sprintf(
                '%d credential(s) got no page (a PDF, a file outside the vault, or a file that is a page already), ask for the document again: %s',
                count($ids), implode(', ', $ids),
            )));
        }
    }

    /** Stops the migration, naming the rows it cannot bring into the rule: it never guesses a value. */
    private function stopOn(string $sql, string $why): void
    {
        $ids = array_column(DB::select($sql), 'id');
        if ($ids !== []) {
            throw new RuntimeException(sprintf('2026_12_22_011010 stops: %s. %d row(s): %s. On a local database run sample:reset first.', $why, count($ids), implode(', ', $ids)));
        }
    }
};
