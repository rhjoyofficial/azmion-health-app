<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * M04 the line of "a doctor now" (plan-WP-12 "Database first", decisions 34, 38 and 41).
 *
 * - queue_entries: `done` with ended_at, so a patient whose consult has ended does not stay "assigned" for ever; the supervisor who
 *   sent an offer (empty: the runner did); when somebody was told that this patient waits.
 * - The database itself refuses a second offer to one doctor and a second patient for one doctor. An offer names its doctor, a patient
 *   who was given a doctor has the doctor, the time and the way.
 * - bookings_one_instant_unique: one patient stands in the line once, also when the patient and a caregiver both press.
 */
return new class extends Migration
{
    /** The states of a booking that is still under way. */
    private const string LIVE = "('pending_payment','in_queue','assigned','in_call')";

    public function up(): void
    {
        $this->stopOn("SELECT id FROM queue_entries WHERE status = 'offered' AND offered_doctor_id IS NULL ORDER BY id", 'an offer names no doctor');
        $this->stopOn(
            "SELECT id FROM queue_entries WHERE status = 'assigned' AND num_nonnulls(assigned_doctor_id, assigned_at, assigned_how) <> 3 ORDER BY id",
            'a patient was given a doctor, but there is no doctor, no time or no way',
        );
        $this->stopOn(
            "SELECT person_id AS id FROM bookings WHERE kind = 'instant' AND status IN ".self::LIVE.' GROUP BY person_id HAVING count(*) > 1 ORDER BY person_id',
            'a person has two live instant bookings',
        );

        Schema::table('queue_entries', function (Blueprint $table): void {
            $table->timestampTz('ended_at', 6)->nullable();
            $table->foreignUuid('offered_by')->nullable()->index()->constrained('users')->restrictOnDelete();
            $table->timestampTz('attention_at', 6)->nullable();
        });
        DB::unprepared(<<<'SQL'
            ALTER TABLE queue_entries DROP CONSTRAINT queue_entries_status_check;
            ALTER TABLE queue_entries
                ADD CONSTRAINT queue_entries_status_check CHECK (status IN ('waiting','offered','assigned','done','left','timed_out'));

            -- The older schema had no word for a consult that has ended. The booking knows it, and when it changed last.
            UPDATE queue_entries q SET status = 'done', ended_at = coalesce(b.cancelled_at, b.updated_at)
              FROM bookings b WHERE b.id = q.booking_id AND q.status = 'assigned' AND b.status NOT IN ('in_queue','assigned','in_call');
            SQL);
        $this->stopOn(
            "SELECT doctor_id AS id FROM (
                SELECT status, CASE status WHEN 'offered' THEN offered_doctor_id ELSE assigned_doctor_id END AS doctor_id
                  FROM queue_entries WHERE status IN ('offered','assigned')) held
              GROUP BY status, doctor_id HAVING count(*) > 1 ORDER BY doctor_id",
            'a doctor holds two offers or two patients',
        );

        DB::unprepared(<<<'SQL'
            ALTER TABLE queue_entries
                ADD CONSTRAINT queue_entries_done_check CHECK (status <> 'done' OR ended_at IS NOT NULL),
                ADD CONSTRAINT queue_entries_offered_doctor_check CHECK (status <> 'offered' OR offered_doctor_id IS NOT NULL),
                -- Counted, not compared, so a NULL never slips through.
                ADD CONSTRAINT queue_entries_assigned_check CHECK (
                    status <> 'assigned' OR num_nonnulls(assigned_doctor_id, assigned_at, assigned_how) = 3);
            -- One offer and one patient for a doctor at a time.
            CREATE UNIQUE INDEX queue_entries_one_offer_unique ON queue_entries (offered_doctor_id) WHERE status = 'offered';
            CREATE UNIQUE INDEX queue_entries_one_patient_unique ON queue_entries (assigned_doctor_id) WHERE status = 'assigned';
            -- Q: patients who were given a doctor long ago and nothing happened.
            CREATE INDEX queue_entries_assigned_index ON queue_entries (assigned_at) WHERE status = 'assigned';
            -- Q: how long the last consults of this queue took, for the expected wait.
            CREATE INDEX queue_entries_done_index ON queue_entries (ended_at DESC) WHERE status = 'done';
            CREATE UNIQUE INDEX bookings_one_instant_unique ON bookings (person_id)
                WHERE kind = 'instant' AND status IN ('pending_payment','in_queue','assigned','in_call');
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP INDEX bookings_one_instant_unique, queue_entries_one_offer_unique, queue_entries_one_patient_unique, queue_entries_assigned_index,
                queue_entries_done_index;
            -- `assigned` is the nearest word the older schema has; the way up reads the end from the booking again.
            UPDATE queue_entries SET status = 'assigned' WHERE status = 'done';
            ALTER TABLE queue_entries
                DROP CONSTRAINT queue_entries_status_check,
                DROP CONSTRAINT queue_entries_done_check,
                DROP CONSTRAINT queue_entries_offered_doctor_check,
                DROP CONSTRAINT queue_entries_assigned_check,
                DROP COLUMN ended_at,
                DROP COLUMN offered_by,
                DROP COLUMN attention_at;
            ALTER TABLE queue_entries
                ADD CONSTRAINT queue_entries_status_check CHECK (status IN ('waiting','offered','assigned','left','timed_out'));
            SQL);
    }

    /** Stops the migration, naming the rows it cannot bring into the rule: it never guesses a value. */
    private function stopOn(string $sql, string $why): void
    {
        $ids = array_column(DB::select($sql), 'id');
        if ($ids !== []) {
            throw new RuntimeException(sprintf('2026_12_28_012030 stops: %s. %d row(s): %s. On a local database run migrate:fresh.', $why, count($ids), implode(', ', $ids)));
        }
    }
};
