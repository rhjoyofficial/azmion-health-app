<?php

declare(strict_types=1);

use App\Core\Database\RowVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * M03 doctors, the application and what follows it (plan-WP-11 decisions 3, 7 to 9, 11, 17, 23, 24, 31, 47, 49, 50, 58).
 *
 * - doctors: two more statuses (draft, changes_requested), the BMDC number as a key ("A-12345" = "a 12345"), the copy
 *   of the registration's end date, hidden, a waiting profile change, the marks of the two account-recovery actions
 *   and the retention override of one rejection. The number is unique only among doctors who can work (approved or
 *   suspended): a stranger who applies with a real doctor's number never locks that doctor out. It is stored in Latin
 *   letters and digits, so its key is never empty (the form turns Bangla digits into Latin ones).
 * - doctors_erased_guard: a tombstone stays one. After erased_at is set the row only loses what still hangs on it (the
 *   two picture references, the copied registration date), so the whole erasure of the row is ONE UPDATE.
 * - doctors_bookable_floor_check: whatever writes `is_bookable`, only an approved, visible, not erased doctor with a
 *   registration end date can carry it.
 * - doctor_status_history and doctor_consent_records are evidence: append-only through doctors_refuse_change(), which
 *   also takes over on doctor_approval_reviews. It lets exactly one thing through: the DELETE of a SAMPLE doctor's rows
 *   while sample:reset holds its door open (the transaction-local flag dorodi.sample_reset, set by SampleRunner only).
 * - doctor_calendars: one row per doctor, the meeting point of everything that changes that doctor's calendar.
 */
return new class extends Migration
{
    /** Columns that do not make a doctor's page stale by themselves; the generated one cannot be named in a trigger. */
    private const array NOT_VERSIONED = ['id', 'bmdc_number_key', 'created_at', 'updated_at'];

    public function up(): void
    {
        Schema::table('doctors', function (Blueprint $table): void {
            $table->timestampTz('submitted_at', 6)->nullable();
            // The tombstone: identity cleared, row and evidence kept.
            $table->timestampTz('erased_at', 6)->nullable();
            // Written by PostgreSQL only.
            $table->text('bmdc_number_key')->storedAs("upper(regexp_replace(bmdc_number, '[^A-Za-z0-9]', '', 'g'))");
            // The end date of the verified registration, kept by the trigger of the next migration.
            $table->date('credentials_valid_until')->nullable();
            $table->boolean('is_hidden')->default(false);
            // A profile change that waits for a reviewer.
            $table->text('pending_bio_en')->nullable();
            $table->text('pending_bio_bn')->nullable();
            $table->foreignUuid('pending_photo_file_id')->nullable()->index()->constrained('files')->nullOnDelete();
            $table->timestampTz('pending_submitted_at', 6)->nullable();
            // Two different admins for a phone change and a second-step reset inside one window.
            $table->timestampTz('phone_changed_at', 6)->nullable();
            $table->foreignUuid('phone_changed_by')->nullable()->index()->constrained('users')->restrictOnDelete();
            $table->timestampTz('second_step_reset_at', 6)->nullable();
            $table->foreignUuid('second_step_reset_by')->nullable()->index()->constrained('users')->restrictOnDelete();
            // One rejection decided otherwise than the settings say.
            $table->timestampTz('reapply_allowed_from', 6)->nullable();
            $table->timestampTz('erase_after', 6)->nullable();
            $table->foreignUuid('retention_override_by')->nullable()->index()->constrained('users')->restrictOnDelete();
            $table->text('retention_override_reason')->nullable();
        });

        $this->stopOn(
            "SELECT id FROM doctors WHERE bmdc_number !~ '^[A-Za-z0-9][A-Za-z0-9 /.-]*$' ORDER BY id",
            'a BMDC number is not written in Latin letters and digits',
        );
        DB::unprepared(<<<'SQL'
            -- The older schema has no draft: a waiting application was sent when its row was made.
            UPDATE doctors SET submitted_at = created_at WHERE status IN ('applied','under_review');
            UPDATE doctors d SET credentials_valid_until = (
                SELECT max(c.expires_on) FROM doctor_credentials c
                 WHERE c.doctor_id = d.id AND c.type = 'bmdc_registration' AND c.status = 'verified');
            SQL);
        $this->stopOn(
            'SELECT id FROM doctors WHERE is_bookable AND credentials_valid_until IS NULL ORDER BY id',
            'a bookable doctor has no verified BMDC registration with an end date',
        );
        $this->stopOn(
            "SELECT id FROM doctors WHERE is_bookable AND status <> 'approved' ORDER BY id",
            'a bookable doctor is not approved',
        );
        $this->stopOn(
            "SELECT id FROM (SELECT id, count(*) OVER (PARTITION BY bmdc_number_key) AS holders FROM doctors WHERE status IN ('approved','suspended')) d
              WHERE holders > 1 ORDER BY id",
            'two approved or suspended doctors carry the same BMDC number',
        );

        Schema::create('doctor_status_history', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('doctor_id')->constrained('doctors')->restrictOnDelete();
            $table->text('from_status')->nullable();
            $table->text('to_status');
            $table->foreignUuid('changed_by')->nullable()->index()->constrained('users')->restrictOnDelete();
            $table->text('reason')->nullable();
            $table->timestampTz('changed_at', 6);
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));

            // Q: a doctor's timeline, and the newest rejection (also serves the doctor_id foreign key).
            $table->index(['doctor_id', 'changed_at']);
        });

        Schema::create('doctor_consent_records', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('doctor_id')->constrained('doctors')->restrictOnDelete();
            $table->foreignUuid('consent_document_id')->index()->constrained('consent_documents')->restrictOnDelete();
            $table->text('action');
            $table->text('method');
            // No FK by design, as on consent_records: device sessions are pruned, the evidence is kept.
            $table->uuid('device_session_id')->nullable();
            $table->foreignUuid('given_by_user_id')->index()->constrained('users')->restrictOnDelete();
            $table->timestampTz('recorded_at', 6);
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
        });

        Schema::create('doctor_calendars', function (Blueprint $table): void {
            $table->foreignUuid('doctor_id')->primary()->constrained('doctors')->cascadeOnDelete();
            // The weekly plan's If-Match number.
            $table->bigInteger('version')->default(0);
            // Raised by every CalendarLock::take(): a real write, so two writers meet at every isolation level.
            $table->bigInteger('lock_seq')->default(0);
            $table->date('generated_through')->nullable();
            $table->timestampTz('reconciled_at', 6)->nullable();
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
        });

        DB::unprepared(<<<'SQL'
            INSERT INTO doctor_calendars (doctor_id) SELECT id FROM doctors;

            ALTER TABLE doctors DROP CONSTRAINT doctors_status_check;
            ALTER TABLE doctors DROP CONSTRAINT doctors_bmdc_number_unique;
            ALTER TABLE doctors
                ADD CONSTRAINT doctors_status_check CHECK (status IN
                    ('draft','applied','under_review','changes_requested','approved','rejected','suspended','left')),
                -- Latin letters and digits: two spellings of one number always meet in bmdc_number_key.
                ADD CONSTRAINT doctors_bmdc_number_check CHECK (bmdc_number ~ '^[A-Za-z0-9][A-Za-z0-9 /.-]*$'),
                -- The queue goes by submitted_at: without it an application waits for ever.
                ADD CONSTRAINT doctors_applied_submitted_check CHECK (status <> 'applied' OR submitted_at IS NOT NULL),
                -- Decision 50 compares the two admins, so a mark always has its time and its actor.
                ADD CONSTRAINT doctors_phone_changed_pair_check CHECK ((phone_changed_at IS NULL) = (phone_changed_by IS NULL)),
                ADD CONSTRAINT doctors_second_step_reset_pair_check CHECK ((second_step_reset_at IS NULL) = (second_step_reset_by IS NULL)),
                ADD CONSTRAINT doctors_bookable_floor_check CHECK (NOT is_bookable OR
                    (status = 'approved' AND NOT is_hidden AND credentials_valid_until IS NOT NULL AND erased_at IS NULL)),
                ADD CONSTRAINT doctors_erased_status_check CHECK (erased_at IS NULL OR
                    status IN ('draft','changes_requested','rejected','left')),
                ADD CONSTRAINT doctors_retention_override_actor_check CHECK (
                    (reapply_allowed_from IS NULL AND erase_after IS NULL)
                    OR (retention_override_by IS NOT NULL AND retention_override_reason IS NOT NULL)),
                -- An override belongs to one rejection: a new application starts without it.
                ADD CONSTRAINT doctors_retention_override_status_check CHECK (
                    num_nonnulls(reapply_allowed_from, erase_after, retention_override_by, retention_override_reason) = 0
                    OR status = 'rejected');
            -- One working doctor per BMDC number, however it is typed; any number of applications may carry it.
            CREATE UNIQUE INDEX doctors_bmdc_number_key_unique ON doctors (bmdc_number_key)
                WHERE status IN ('approved','suspended');
            -- Q: the application queue, oldest first (AD-10).
            CREATE INDEX doctors_application_queue_index ON doctors (submitted_at) WHERE status IN ('applied','under_review');
            -- Q: profile changes waiting for a reviewer (AD-10).
            CREATE INDEX doctors_pending_profile_index ON doctors (pending_submitted_at) WHERE pending_submitted_at IS NOT NULL;
            -- Q: the nightly wipe of rejected applications.
            CREATE INDEX doctors_rejected_to_wipe_index ON doctors (id) WHERE status = 'rejected' AND erased_at IS NULL;

            CREATE OR REPLACE FUNCTION doctors_erased_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                -- The generated key has no value yet in a BEFORE trigger. The other three may only go to NULL: a deleted
                -- picture and a deleted registration do that by themselves.
                loose text[] := '{updated_at,bmdc_number_key,credentials_valid_until,photo_file_id,pending_photo_file_id}';
            BEGIN
                IF (to_jsonb(NEW) - loose) = (to_jsonb(OLD) - loose)
                   AND (NEW.credentials_valid_until IS NULL OR NEW.credentials_valid_until IS NOT DISTINCT FROM OLD.credentials_valid_until)
                   AND (NEW.photo_file_id IS NULL OR NEW.photo_file_id IS NOT DISTINCT FROM OLD.photo_file_id)
                   AND (NEW.pending_photo_file_id IS NULL OR NEW.pending_photo_file_id IS NOT DISTINCT FROM OLD.pending_photo_file_id) THEN
                    RETURN NEW;
                END IF;
                RAISE EXCEPTION 'doctor % is erased: this UPDATE is refused', OLD.id USING ERRCODE = 'restrict_violation';
            END;
            $$;
            CREATE TRIGGER doctors_erased_guard BEFORE UPDATE ON doctors
                FOR EACH ROW WHEN (OLD.erased_at IS NOT NULL) EXECUTE FUNCTION doctors_erased_guard();

            -- A row of this table can never be put right, so a wrong word is refused.
            ALTER TABLE doctor_status_history
                ADD CONSTRAINT doctor_status_history_from_status_check CHECK (from_status IN
                    ('draft','applied','under_review','changes_requested','approved','rejected','suspended','left')),
                ADD CONSTRAINT doctor_status_history_to_status_check CHECK (to_status IN
                    ('draft','applied','under_review','changes_requested','approved','rejected','suspended','left'));

            ALTER TABLE doctor_consent_records
                ADD CONSTRAINT doctor_consent_records_action_check CHECK (action IN ('given','withdrawn')),
                ADD CONSTRAINT doctor_consent_records_method_check CHECK (method = 'in_app_tick');
            -- Q: a doctor's newest consent (also serves the doctor_id foreign key).
            CREATE INDEX doctor_consent_records_current_index ON doctor_consent_records (doctor_id, recorded_at DESC);

            -- The evidence tables of doctors: UPDATE never, DELETE only of a sample doctor's rows while the sample reset
            -- holds its door open. No other door (erasure, "left") opens them: the evidence stays.
            CREATE OR REPLACE FUNCTION doctors_refuse_change() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                sample_doctor boolean;
            BEGIN
                IF TG_OP = 'DELETE' AND coalesce(current_setting('dorodi.sample_reset', true), '') = 'on' THEN
                    IF TG_TABLE_NAME = 'duty_status_events' THEN
                        SELECT d.is_sample INTO sample_doctor
                          FROM duty_shift_members m JOIN doctors d ON d.id = m.doctor_id
                         WHERE m.id = OLD.duty_shift_member_id;
                    ELSE
                        SELECT d.is_sample INTO sample_doctor FROM doctors d WHERE d.id = OLD.doctor_id;
                    END IF;
                    IF sample_doctor THEN
                        RETURN OLD;
                    END IF;
                END IF;
                RAISE EXCEPTION 'append-only table %: % refused', TG_TABLE_NAME, TG_OP
                    USING ERRCODE = 'restrict_violation';
            END;
            $$;

            CREATE TRIGGER doctor_status_history_append_only BEFORE UPDATE OR DELETE ON doctor_status_history
                FOR EACH ROW EXECUTE FUNCTION doctors_refuse_change();
            CREATE TRIGGER doctor_status_history_no_truncate BEFORE TRUNCATE ON doctor_status_history
                FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();
            CREATE TRIGGER doctor_consent_records_append_only BEFORE UPDATE OR DELETE ON doctor_consent_records
                FOR EACH ROW EXECUTE FUNCTION doctors_refuse_change();
            CREATE TRIGGER doctor_consent_records_no_truncate BEFORE TRUNCATE ON doctor_consent_records
                FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();
            DROP TRIGGER doctor_approval_reviews_append_only ON doctor_approval_reviews;
            CREATE TRIGGER doctor_approval_reviews_append_only BEFORE UPDATE OR DELETE ON doctor_approval_reviews
                FOR EACH ROW EXECUTE FUNCTION doctors_refuse_change();
            SQL);

        RowVersion::guard('doctors', array_values(array_diff(Schema::getColumnListing('doctors'), self::NOT_VERSIONED)));
        RowVersion::guard('departments');
        RowVersion::guard('specialities');
    }

    public function down(): void
    {
        $this->stopOn(
            "SELECT id FROM doctors WHERE status IN ('draft','changes_requested') ORDER BY id",
            'a doctor has a status the older schema does not know (draft, changes_requested)',
        );
        $this->stopOn(
            'SELECT id FROM (SELECT id, count(*) OVER (PARTITION BY bmdc_number) AS holders FROM doctors) d WHERE holders > 1 ORDER BY id',
            'two doctor rows share one BMDC number, which the older schema refuses',
        );

        RowVersion::unguard('specialities');
        RowVersion::unguard('departments');
        RowVersion::unguard('doctors');

        Schema::dropIfExists('doctor_calendars');
        Schema::dropIfExists('doctor_consent_records');
        Schema::dropIfExists('doctor_status_history');

        DB::unprepared(<<<'SQL'
            DROP TRIGGER doctor_approval_reviews_append_only ON doctor_approval_reviews;
            CREATE TRIGGER doctor_approval_reviews_append_only BEFORE UPDATE OR DELETE ON doctor_approval_reviews
                FOR EACH ROW EXECUTE FUNCTION core_refuse_change();
            DROP FUNCTION doctors_refuse_change();
            DROP TRIGGER doctors_erased_guard ON doctors;
            DROP FUNCTION doctors_erased_guard();

            DROP INDEX doctors_bmdc_number_key_unique, doctors_application_queue_index, doctors_pending_profile_index,
                doctors_rejected_to_wipe_index;
            ALTER TABLE doctors
                DROP CONSTRAINT doctors_status_check,
                DROP CONSTRAINT doctors_bmdc_number_check,
                DROP CONSTRAINT doctors_applied_submitted_check,
                DROP CONSTRAINT doctors_phone_changed_pair_check,
                DROP CONSTRAINT doctors_second_step_reset_pair_check,
                DROP CONSTRAINT doctors_bookable_floor_check,
                DROP CONSTRAINT doctors_erased_status_check,
                DROP CONSTRAINT doctors_retention_override_actor_check,
                DROP CONSTRAINT doctors_retention_override_status_check;
            ALTER TABLE doctors
                DROP COLUMN submitted_at,
                DROP COLUMN erased_at,
                DROP COLUMN bmdc_number_key,
                DROP COLUMN credentials_valid_until,
                DROP COLUMN is_hidden,
                DROP COLUMN pending_bio_en,
                DROP COLUMN pending_bio_bn,
                DROP COLUMN pending_photo_file_id,
                DROP COLUMN pending_submitted_at,
                DROP COLUMN phone_changed_at,
                DROP COLUMN phone_changed_by,
                DROP COLUMN second_step_reset_at,
                DROP COLUMN second_step_reset_by,
                DROP COLUMN reapply_allowed_from,
                DROP COLUMN erase_after,
                DROP COLUMN retention_override_by,
                DROP COLUMN retention_override_reason;
            ALTER TABLE doctors
                ADD CONSTRAINT doctors_status_check CHECK (status IN ('applied','under_review','approved','rejected','suspended','left')),
                ADD CONSTRAINT doctors_bmdc_number_unique UNIQUE (bmdc_number);
            SQL);
    }

    /** Stops the migration, naming the rows it cannot bring into the rule: it never guesses a value. */
    private function stopOn(string $sql, string $why): void
    {
        $ids = array_column(DB::select($sql), 'id');
        if ($ids !== []) {
            throw new RuntimeException(sprintf('2026_12_22_011000 stops: %s. %d row(s): %s. On a local database run sample:reset first.', $why, count($ids), implode(', ', $ids)));
        }
    }
};
