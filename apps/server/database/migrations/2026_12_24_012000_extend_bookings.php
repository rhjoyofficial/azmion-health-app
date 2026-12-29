<?php

declare(strict_types=1);

use App\Core\Database\RowVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * M04 the booking core (plan-WP-12 "Database first", decisions 15 to 18, 28, 29, 31).
 *
 * - booking_number_seq: BK-<Dhaka year>-<at least 6 digits>. The count never starts again in a new year; gaps are fine.
 * - bookings: the end of the hold (pay_by), the price row and our share on the day of the booking, the cancel, move and
 *   no-show rules as they were shown to the patient (rules), the doctor who cannot come and the call of the office, and
 *   what is owed back: share, reason and time are written together, in the transaction that ends the booking. WP-13 settles.
 * - bookings_slot_guard has one more rule than WP-03 gave it: a live booking sits on a slot that is held or booked, so a
 *   time nobody took can never carry one. bookings_kind_slot_check: only instant and alert follow-up have no time.
 * - booking_moves (append-only): a move keeps the booking, its number, consult and payment; this table remembers the old time.
 * - zz_row_version on bookings: a move or a cancel from an old page is refused (App\Core\Database\RowVersion). The call of the
 *   office does not count: the patient does what they were told on the phone, often on a page that is already open.
 * - bookings_pay_by_index takes the place of bookings_pending_payment_index: the clean-up job asks for the end of the hold.
 */
return new class extends Migration
{
    private const array NOT_VERSIONED = ['id', 'created_at', 'updated_at', 'doctor_out_called_at', 'doctor_out_called_by'];

    private const string LIVE = "('pending_payment','confirmed','in_queue','assigned','in_call','completed')";

    public function up(): void
    {
        $this->stopOn(
            'SELECT b.id FROM bookings b JOIN slots s ON s.id = b.slot_id
              WHERE b.status IN '.self::LIVE." AND s.status NOT IN ('held','booked') ORDER BY b.id",
            'a live booking sits on a slot that nobody holds',
        );
        $this->stopOn(
            "SELECT id FROM bookings WHERE slot_id IS NULL AND kind NOT IN ('instant','alert_followup') ORDER BY id",
            'a booking that needs a time has none',
        );

        // Owned by the column, so it goes with the table: migrate:fresh drops tables and leaves a sequence of its own behind.
        DB::unprepared('CREATE SEQUENCE booking_number_seq OWNED BY bookings.number');
        Schema::table('bookings', function (Blueprint $table): void {
            $table->timestampTz('pay_by', 6)->nullable();
            $table->foreignUuid('fee_schedule_id')->nullable()->index()->constrained('fee_schedules')->restrictOnDelete();
            $table->integer('platform_fee_bp')->nullable();
            $table->jsonb('rules')->default(DB::raw("'{}'::jsonb"));
            $table->timestampTz('doctor_out_since', 6)->nullable();
            $table->timestampTz('doctor_out_called_at', 6)->nullable();
            $table->foreignUuid('doctor_out_called_by')->nullable()->index()->constrained('users')->restrictOnDelete();
            $table->integer('refund_bp')->nullable();
            $table->text('refund_reason')->nullable();
            $table->timestampTz('refund_decided_at', 6)->nullable();
            $table->timestampTz('refund_settled_at', 6)->nullable();
            $table->text('refund_to')->nullable();
        });

        Schema::create('booking_moves', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            // CASCADE as in booking_status_history: its guard refuses it, so a moved booking is never deleted by itself.
            $table->foreignUuid('booking_id')->constrained('bookings')->cascadeOnDelete();
            $table->timestampTz('from_start', 6);
            $table->timestampTz('to_start', 6);
            $table->foreignUuid('moved_by')->index()->constrained('users')->restrictOnDelete();
            $table->text('cause');
            $table->timestampTz('moved_at', 6);
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));

            // Q: the moves of a booking, for the limit and for the share of a cancel (also serves the booking_id foreign key).
            $table->index(['booking_id', 'moved_at']);
        });

        DB::unprepared(<<<'SQL'
            -- The numbers go on after the highest one there is; an empty table starts at 1.
            SELECT setval('booking_number_seq', max((regexp_match(number, '^BK-\d{4}-(\d{1,15})$'))[1]::bigint))
              FROM bookings HAVING max((regexp_match(number, '^BK-\d{4}-(\d{1,15})$'))[1]::bigint) > 0;

            -- The hold minutes as they stand in the settings now, else the default, else 10 (settings never seeded).
            UPDATE bookings SET pay_by = created_at + make_interval(mins => coalesce(
                (SELECT CASE WHEN c.action = 'set' THEN (c.new_value #>> '{}')::int END
                   FROM setting_changes c
                  WHERE c.key = 'booking.hold_minutes' AND c.scope_type = 'global' AND c.action <> 'cancel' AND c.effective_from <= now()
                    AND NOT EXISTS (SELECT 1 FROM setting_changes x WHERE x.cancels_change_id = c.id)
                  ORDER BY c.effective_from DESC, c.version DESC LIMIT 1),
                (SELECT (d.default_value #>> '{}')::int FROM setting_definitions d WHERE d.key = 'booking.hold_minutes'),
                10))
             WHERE status = 'pending_payment';

            ALTER TABLE bookings
                ADD CONSTRAINT bookings_pay_by_check CHECK (status <> 'pending_payment' OR pay_by IS NOT NULL),
                ADD CONSTRAINT bookings_kind_slot_check CHECK (kind IN ('instant','alert_followup') OR slot_id IS NOT NULL),
                ADD CONSTRAINT bookings_platform_fee_bp_check CHECK (platform_fee_bp BETWEEN 0 AND 10000),
                ADD CONSTRAINT bookings_rules_check CHECK (jsonb_typeof(rules) = 'object'),
                ADD CONSTRAINT bookings_doctor_out_called_check CHECK ((doctor_out_called_at IS NULL) = (doctor_out_called_by IS NULL)),
                ADD CONSTRAINT bookings_refund_bp_check CHECK (refund_bp BETWEEN 0 AND 10000),
                ADD CONSTRAINT bookings_refund_reason_check CHECK (refund_reason IN ('patient_cancel','doctor_unavailable',
                    'office_cancel','instant_queue_timeout','queue_left','hold_expired_paid','doctor_no_show','patient_no_show')),
                -- Counted, not compared, so a NULL never slips through.
                ADD CONSTRAINT bookings_refund_decided_check CHECK (num_nonnulls(refund_bp, refund_reason, refund_decided_at) IN (0, 3)),
                ADD CONSTRAINT bookings_refund_settled_check CHECK (refund_settled_at IS NULL OR refund_decided_at IS NOT NULL),
                ADD CONSTRAINT bookings_refund_to_check CHECK (refund_to IN ('original_method','wallet')),
                ADD CONSTRAINT bookings_refund_to_decided_check CHECK (refund_to IS NULL OR refund_decided_at IS NOT NULL);

            DROP INDEX bookings_pending_payment_index;
            -- Q: unpaid bookings whose time is over (the clean-up job).
            CREATE INDEX bookings_pay_by_index ON bookings (pay_by) WHERE status = 'pending_payment';
            -- Q: my consults, newest first; did this person see this doctor before.
            CREATE INDEX bookings_newest_index ON bookings (person_id, created_at DESC, id DESC);
            -- Q: the office list of one day.
            CREATE INDEX bookings_office_index ON bookings (scheduled_start DESC, id DESC) WHERE scheduled_start IS NOT NULL;
            -- Q: what is owed back and not settled (WP-13).
            CREATE INDEX bookings_refund_due_index ON bookings (refund_decided_at)
                WHERE refund_decided_at IS NOT NULL AND refund_settled_at IS NULL;
            -- Q: bookings to look at for a no-show.
            CREATE INDEX bookings_noshow_index ON bookings (scheduled_start) WHERE status = 'confirmed';

            ALTER TABLE booking_moves ADD CONSTRAINT booking_moves_cause_check CHECK (cause IN ('patient','doctor_out'));

            -- The history and the moves of a booking are append-only, with one door (plan-WP-11 decision 49): while the reset of
            -- sample data has its flag on, the rows of a SAMPLE PERSON may be deleted. A sample doctor is not enough. The reset
            -- deletes them before their booking: in a cascade the booking is gone when this asks, and the answer is no.
            CREATE OR REPLACE FUNCTION booking_history_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' AND coalesce(current_setting('dorodi.sample_reset', true), '') = 'on'
                   AND EXISTS (SELECT 1 FROM bookings b JOIN persons p ON p.id = b.person_id WHERE b.id = OLD.booking_id AND p.is_sample) THEN
                    RETURN OLD;
                END IF;
                RAISE EXCEPTION 'append-only table %: % refused', TG_TABLE_NAME, TG_OP USING ERRCODE = 'restrict_violation';
            END;
            $$;
            CREATE TRIGGER booking_moves_append_only BEFORE UPDATE OR DELETE ON booking_moves
                FOR EACH ROW EXECUTE FUNCTION booking_history_guard();
            DROP TRIGGER booking_status_history_append_only ON booking_status_history;
            CREATE TRIGGER booking_status_history_append_only BEFORE UPDATE OR DELETE ON booking_status_history
                FOR EACH ROW EXECUTE FUNCTION booking_history_guard();
            CREATE TRIGGER booking_moves_no_truncate BEFORE TRUNCATE ON booking_moves
                FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();
            SQL);

        // The guard of WP-03 with one more rule, the last IF.
        $this->slotGuard(<<<'SQL'

                IF slot.status NOT IN ('held','booked')
                   AND NEW.status IN ('pending_payment','confirmed','in_queue','assigned','in_call','completed') THEN
                    RAISE EXCEPTION 'slot % is %: a live booking needs a held or booked slot', NEW.slot_id, slot.status
                        USING ERRCODE = 'check_violation';
                END IF;
            SQL);

        RowVersion::guard('bookings', array_values(array_diff(Schema::getColumnListing('bookings'), self::NOT_VERSIONED)));
    }

    public function down(): void
    {
        $this->stopOn(
            'SELECT id FROM bookings WHERE refund_decided_at IS NOT NULL AND refund_settled_at IS NULL ORDER BY id',
            'money is owed back and not settled',
        );

        RowVersion::unguard('bookings');
        $this->slotGuard('');
        DB::unprepared(<<<'SQL'
            DROP TABLE booking_moves;
            DROP TRIGGER booking_status_history_append_only ON booking_status_history;
            CREATE TRIGGER booking_status_history_append_only BEFORE UPDATE OR DELETE ON booking_status_history
                FOR EACH ROW EXECUTE FUNCTION core_refuse_change();
            DROP FUNCTION booking_history_guard();
            DROP INDEX bookings_pay_by_index, bookings_newest_index, bookings_office_index, bookings_refund_due_index, bookings_noshow_index;
            CREATE INDEX bookings_pending_payment_index ON bookings (status, created_at) WHERE status = 'pending_payment';
            -- The CHECKs of the new columns go with them.
            ALTER TABLE bookings
                DROP CONSTRAINT bookings_pay_by_check,
                DROP CONSTRAINT bookings_kind_slot_check,
                DROP COLUMN pay_by,
                DROP COLUMN fee_schedule_id,
                DROP COLUMN platform_fee_bp,
                DROP COLUMN rules,
                DROP COLUMN doctor_out_since,
                DROP COLUMN doctor_out_called_at,
                DROP COLUMN doctor_out_called_by,
                DROP COLUMN refund_bp,
                DROP COLUMN refund_reason,
                DROP COLUMN refund_decided_at,
                DROP COLUMN refund_settled_at,
                DROP COLUMN refund_to;
            DROP SEQUENCE booking_number_seq;
            SQL);
    }

    /**
     * bookings_slot_guard() word for word as 2026_12_12_000400 wrote it, with $lastRule before its end.
     *
     * @param  literal-string  $lastRule
     */
    private function slotGuard(string $lastRule): void
    {
        DB::unprepared(<<<SQL
            CREATE OR REPLACE FUNCTION bookings_slot_guard() RETURNS trigger
            LANGUAGE plpgsql AS \$\$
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
                END IF;{$lastRule}
                RETURN NEW;
            END;
            \$\$;
            SQL);
    }

    /** Stops the migration, naming the rows it cannot bring into the rule: it never guesses a value. */
    private function stopOn(string $sql, string $why): void
    {
        $ids = array_column(DB::select($sql), 'id');
        if ($ids !== []) {
            throw new RuntimeException(sprintf('2026_12_24_012000 stops: %s. %d row(s): %s. On a local database run migrate:fresh.', $why, count($ids), implode(', ', $ids)));
        }
    }
};
