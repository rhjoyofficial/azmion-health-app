<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * M04 bookings (spec/02 section 5, FR-BKG-01 to 04, 13): bookings, the slots.booking_id FK, booking_status_history,
 * queue_entries.
 * - Double-booking guard 2 lives here: one slot carries at most one live booking (partial UNIQUE on slot_id).
 *   "Live" = every status that holds the slot, the queue statuses included (verifier round 1: spec/02 listed four,
 *   which let a slotted booking in 'assigned' or 'in_queue' sit next to a confirmed one).
 * - The slot and its booking always agree (verifier round 1): a booking with a slot names that slot's doctor; a live
 *   booking never sits on a void slot; a slot carrying a live booking cannot be voided; slots.booking_id only names
 *   a booking of that same slot; a booking starts when its slot starts; a slot with a live booking cannot change
 *   doctor or times; a booking cannot leave a slot that still names it (verifier rounds 1 and 2). The booking side
 *   makes a no-op UPDATE of the slot row, so a void or move in flight is waited for (serialization error at
 *   REPEATABLE READ).
 *   Guard 1 (no overlapping live slots of one doctor) is the EXCLUDE on slots (2026_12_12_000320).
 * - slots and bookings point at each other: slots came first, so slots.booking_id gets its FK here, and down()
 *   drops that FK before the tables.
 * - Columns whose target table is built later are plain indexed uuids (plan-WP-03 decision 1; the WP that builds
 *   the target adds the FK): checkout_id (checkouts, WP-04), critical_alert_id (critical_alerts, WP-04),
 *   parent_consult_id (consults, WP-04), entitlement_usage_id (entitlement_usages, WP-05), upazila_id (areas, WP-05),
 *   queue_entries.refund_id (refunds, WP-04). bookings.danger_check_id gets its FK in 2026_12_12_000410, where
 *   danger_sign_checks is created.
 * - cancelled_by and booking_status_history.changed_by have no FK: spec/02 names none.
 * - Booking numbers (BK-2026-000123): the column and its UNIQUE are built here; the generator is WP-12 (decision 11).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bookings', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->text('number')->unique();
            // Indexed by bookings_person_index below.
            $table->foreignUuid('person_id')->constrained('persons')->restrictOnDelete();
            // Indexed by bookings_booked_by_index below.
            $table->foreignUuid('booked_by_user_id')->constrained('users')->restrictOnDelete();
            $table->boolean('acting_for');
            $table->foreignUuid('assisted_by_user_id')->nullable()->index()->constrained('users')->restrictOnDelete();
            $table->text('kind');
            $table->uuid('critical_alert_id')->nullable()->index();
            $table->text('mode');
            $table->text('label');
            $table->foreignUuid('speciality_id')->index()->constrained('specialities')->restrictOnDelete();
            // Indexed by bookings_doctor_queue_index below (doctors are never deleted, only suspended).
            $table->foreignUuid('doctor_id')->nullable()->constrained('doctors')->restrictOnDelete();
            // Full index as well as the guard-2 partial UNIQUE: the slot retention job deletes old slots, and each
            // delete must find cancelled or expired bookings on the slot too (RESTRICT check).
            $table->foreignUuid('slot_id')->nullable()->index()->constrained('slots')->restrictOnDelete();
            $table->timestampTz('scheduled_start', 6)->nullable();
            $table->text('status');
            $table->bigInteger('fee_taka');
            $table->uuid('checkout_id')->nullable()->index();
            $table->uuid('parent_consult_id')->nullable()->index();
            $table->uuid('rescheduled_from_id')->nullable()->index();
            // FK danger_sign_checks RESTRICT is added by 2026_12_12_000410 (the table is created there).
            $table->uuid('danger_check_id')->nullable()->index();
            $table->uuid('entitlement_usage_id')->nullable()->index();
            $table->uuid('upazila_id')->nullable()->index();
            $table->timestampTz('cancelled_at', 6)->nullable();
            $table->uuid('cancelled_by')->nullable();
            $table->text('cancel_reason')->nullable();
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
        });

        // A self reference must wait for the primary key, which Laravel adds after the table.
        Schema::table('bookings', function (Blueprint $table): void {
            $table->foreign('rescheduled_from_id')->references('id')->on('bookings')->restrictOnDelete();
        });

        Schema::create('booking_status_history', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            // CASCADE as spec/02 says; a delete of the booking is still refused, because the cascade tries to
            // delete history rows and the append-only trigger refuses that. Correct: bookings are never deleted.
            $table->foreignUuid('booking_id')->constrained('bookings')->cascadeOnDelete();
            $table->text('from_status')->nullable();
            $table->text('to_status');
            $table->uuid('changed_by')->nullable();
            $table->text('reason')->nullable();
            $table->timestampTz('changed_at', 6);
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));

            // Q: a booking's timeline (also serves the booking_id foreign key).
            $table->index(['booking_id', 'changed_at']);
        });

        Schema::create('queue_entries', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('booking_id')->unique()->constrained('bookings')->cascadeOnDelete();
            $table->foreignUuid('duty_shift_id')->nullable()->index()->constrained('duty_shifts')->restrictOnDelete();
            // Indexed by queue_entries_waiting_index below (specialities are retired, not deleted).
            $table->foreignUuid('speciality_id')->constrained('specialities')->restrictOnDelete();
            $table->timestampTz('entered_at', 6);
            $table->smallInteger('priority')->default(0);
            $table->text('status');
            $table->foreignUuid('offered_doctor_id')->nullable()->index()->constrained('doctors')->restrictOnDelete();
            $table->timestampTz('offer_expires_at', 6)->nullable();
            $table->rawColumn('declined_doctor_ids', 'uuid[]')->default(DB::raw("'{}'::uuid[]"));
            $table->foreignUuid('assigned_doctor_id')->nullable()->index()->constrained('doctors')->restrictOnDelete();
            $table->timestampTz('assigned_at', 6)->nullable();
            $table->timestampTz('max_wait_until', 6);
            $table->uuid('refund_id')->nullable()->index();
            $table->integer('estimated_wait_s')->nullable();
            $table->text('assigned_how')->nullable();
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE bookings
                ADD CONSTRAINT bookings_kind_check CHECK (kind IN
                    ('scheduled','instant','follow_up','referral','report_followup','alert_followup')),
                ADD CONSTRAINT bookings_mode_check CHECK (mode IN ('video','audio')),
                ADD CONSTRAINT bookings_label_check CHECK (label IN ('first','follow_up','bmdc_follow_up')),
                ADD CONSTRAINT bookings_status_check CHECK (status IN ('pending_payment','confirmed','in_queue','assigned',
                    'in_call','completed','cancelled','no_show_patient','no_show_doctor','expired','rescheduled')),
                ADD CONSTRAINT bookings_fee_taka_check CHECK (fee_taka >= 0),
                ADD CONSTRAINT bookings_scheduled_slot_check CHECK (kind <> 'scheduled' OR slot_id IS NOT NULL),
                ADD CONSTRAINT bookings_alert_followup_check CHECK (kind <> 'alert_followup' OR critical_alert_id IS NOT NULL);

            -- No double booking, guard 2: one slot carries at most one live booking, even under parallel requests.
            -- A cancelled, expired, no-show or rescheduled booking frees the slot for the next one.
            CREATE UNIQUE INDEX bookings_one_live_per_slot_unique ON bookings (slot_id)
                WHERE status IN ('pending_payment','confirmed','in_queue','assigned','in_call','completed');
            -- Q: my bookings (also serves the person_id foreign key).
            CREATE INDEX bookings_person_index ON bookings (person_id, scheduled_start DESC);
            -- Q: doctor today queue (FR-DPT-01).
            CREATE INDEX bookings_doctor_queue_index ON bookings (doctor_id, scheduled_start)
                WHERE status IN ('confirmed','assigned','in_call');
            -- Q: expiry job for unpaid bookings.
            CREATE INDEX bookings_pending_payment_index ON bookings (status, created_at) WHERE status = 'pending_payment';
            -- Q: bookings I made for others (also serves the booked_by_user_id foreign key).
            CREATE INDEX bookings_booked_by_index ON bookings (booked_by_user_id, created_at DESC);

            -- slots.booking_id may only name a booking of THAT slot (verifier round 3): a two-column FK makes the
            -- database itself refuse a mismatch on every write path (INSERT included), and PostgreSQL's FK locking
            -- (a key update of bookings.slot_id takes FOR UPDATE, the FK check KEY SHARE) serialises a slot and its
            -- booking changing at the same moment. The triggers below only give friendlier messages first.
            ALTER TABLE bookings ADD CONSTRAINT bookings_id_slot_unique UNIQUE (id, slot_id);
            ALTER TABLE slots
                ADD CONSTRAINT slots_booking_id_foreign FOREIGN KEY (booking_id, id) REFERENCES bookings (id, slot_id)
                    ON DELETE SET NULL (booking_id);

            CREATE OR REPLACE FUNCTION bookings_slot_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                slot record;
            BEGIN
                -- Moving a booking off a slot that still names it would leave that slot pointing at a booking it
                -- no longer carries (verifier round 2). Clear slots.booking_id first.
                IF TG_OP = 'UPDATE' AND OLD.slot_id IS NOT NULL AND NEW.slot_id IS DISTINCT FROM OLD.slot_id
                   AND EXISTS (SELECT 1 FROM slots WHERE id = OLD.slot_id AND booking_id = OLD.id) THEN
                    RAISE EXCEPTION 'slot % still names booking %; clear slots.booking_id before moving the booking',
                        OLD.slot_id, OLD.id USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.slot_id IS NULL THEN
                    RETURN NEW;
                END IF;
                -- A no-op UPDATE of the slot row, not only a lock: a void or move of this slot in flight is waited
                -- for, and at REPEATABLE READ the later of the two gets a serialization error (repo CLAUDE.md trap).
                UPDATE slots SET updated_at = updated_at WHERE id = NEW.slot_id
                    RETURNING doctor_id, status, starts_at INTO slot;
                IF NOT FOUND THEN
                    RETURN NEW; -- the slot FK reports it
                END IF;
                IF NEW.doctor_id IS DISTINCT FROM slot.doctor_id THEN
                    RAISE EXCEPTION 'booking doctor % is not the doctor of slot %', NEW.doctor_id, NEW.slot_id
                        USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.scheduled_start IS DISTINCT FROM slot.starts_at THEN
                    RAISE EXCEPTION 'booking % does not start when slot % starts (%)', NEW.number, NEW.slot_id, slot.starts_at
                        USING ERRCODE = 'check_violation';
                END IF;
                IF slot.status = 'void'
                   AND NEW.status IN ('pending_payment','confirmed','in_queue','assigned','in_call','completed') THEN
                    RAISE EXCEPTION 'slot % is void and cannot carry a live booking', NEW.slot_id
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER bookings_slot_guard BEFORE INSERT OR UPDATE OF slot_id, doctor_id, scheduled_start, status ON bookings
                FOR EACH ROW EXECUTE FUNCTION bookings_slot_guard();

            CREATE OR REPLACE FUNCTION slots_booking_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                live_id uuid;
                booking_slot uuid;
            BEGIN
                IF NEW.booking_id IS NOT NULL AND NEW.booking_id IS DISTINCT FROM OLD.booking_id THEN
                    SELECT slot_id INTO booking_slot FROM bookings WHERE id = NEW.booking_id;
                    -- A booking id that does not exist is left to the FK, which names it.
                    IF FOUND AND booking_slot IS DISTINCT FROM NEW.id THEN
                        RAISE EXCEPTION 'booking % belongs to slot %, not to slot %', NEW.booking_id, booking_slot, NEW.id
                            USING ERRCODE = 'check_violation';
                    END IF;
                END IF;
                -- Voiding a slot, or giving it another doctor or other times, would leave its live booking behind
                -- (verifier round 2: a moved slot freed the doctor's time for a second booking).
                -- Reopening it too: an open slot under a live booking would be offered as free (verifier round 3).
                IF (NEW.status IN ('void','open') AND OLD.status IS DISTINCT FROM NEW.status)
                   OR (NEW.doctor_id, NEW.starts_at, NEW.ends_at) IS DISTINCT FROM (OLD.doctor_id, OLD.starts_at, OLD.ends_at) THEN
                    SELECT id INTO live_id FROM bookings
                        WHERE slot_id = NEW.id
                          AND status IN ('pending_payment','confirmed','in_queue','assigned','in_call','completed')
                        LIMIT 1;
                    IF live_id IS NOT NULL THEN
                        RAISE EXCEPTION 'slot % carries live booking % and cannot be voided, reopened, moved or given to another doctor',
                            NEW.id, live_id USING ERRCODE = 'check_violation';
                    END IF;
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER slots_booking_guard BEFORE UPDATE OF booking_id, status, doctor_id, starts_at, ends_at ON slots
                FOR EACH ROW EXECUTE FUNCTION slots_booking_guard();

            CREATE TRIGGER booking_status_history_append_only BEFORE UPDATE OR DELETE ON booking_status_history
                FOR EACH ROW EXECUTE FUNCTION core_refuse_change();
            CREATE TRIGGER booking_status_history_no_truncate BEFORE TRUNCATE ON booking_status_history
                FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();

            ALTER TABLE queue_entries
                ADD CONSTRAINT queue_entries_status_check CHECK (status IN ('waiting','offered','assigned','left','timed_out')),
                ADD CONSTRAINT queue_entries_offer_expiry_check CHECK (status <> 'offered' OR offer_expires_at IS NOT NULL),
                ADD CONSTRAINT queue_entries_assigned_how_check CHECK (assigned_how IN ('offer_accepted','supervisor'));
            -- Q: next patient in line.
            CREATE INDEX queue_entries_waiting_index ON queue_entries (speciality_id, status, priority DESC, entered_at)
                WHERE status = 'waiting';
            -- Q: timeout + auto refund job.
            CREATE INDEX queue_entries_max_wait_index ON queue_entries (max_wait_until) WHERE status IN ('waiting','offered');
            -- Q: re-offer job.
            CREATE INDEX queue_entries_offer_expiry_index ON queue_entries (offer_expires_at) WHERE status = 'offered';
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS slots_booking_guard ON slots;
            DROP FUNCTION IF EXISTS slots_booking_guard();
            ALTER TABLE slots DROP CONSTRAINT IF EXISTS slots_booking_id_foreign;
            SQL);
        Schema::dropIfExists('queue_entries');
        // The append-only triggers go with the table; core_refuse_change() belongs to the WP-02 kit and stays.
        Schema::dropIfExists('booking_status_history');
        Schema::dropIfExists('bookings');
        DB::unprepared('DROP FUNCTION IF EXISTS bookings_slot_guard()');
    }
};
