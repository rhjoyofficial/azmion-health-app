<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * M04, a move by the doctor (plan-WP-19 decision 18 and Default 2).
 *
 * - Two more causes: `doctor_moved` (another time of the same doctor), `doctor_passed` (the same time with another doctor). Neither counts
 *   for the patient, and after either everything goes back until the start.
 * - agreed_at: the patient has tapped "fits me" on a time that the doctor chose. From then on the usual no-show rule counts. The table
 *   stays append-only but for this one column, which is set once.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE booking_moves
                DROP CONSTRAINT booking_moves_cause_check,
                ADD COLUMN agreed_at timestamptz(6) NULL,
                ADD CONSTRAINT booking_moves_cause_check CHECK (cause IN ('patient','doctor_out','doctor_moved','doctor_passed')),
                ADD CONSTRAINT booking_moves_agreed_check CHECK (agreed_at IS NULL OR cause = 'doctor_moved'),
                ADD CONSTRAINT booking_moves_agreed_after_check CHECK (agreed_at >= moved_at);
            SQL);
        $this->guard(<<<'SQL'

                            IF TG_OP = 'UPDATE' AND TG_TABLE_NAME = 'booking_moves' THEN
                                IF OLD.agreed_at IS NULL AND NEW.agreed_at IS NOT NULL AND to_jsonb(NEW) - 'agreed_at' = to_jsonb(OLD) - 'agreed_at' THEN
                                    RETURN NEW;
                                END IF;
                            END IF;
            SQL);
    }

    public function down(): void
    {
        $ids = DB::table('booking_moves')->whereIn('cause', ['doctor_moved', 'doctor_passed'])->orderBy('id')->pluck('id')->all();
        if ($ids !== []) {
            throw new RuntimeException('2026_12_29_019010 cannot go back: '.count($ids).' move(s) by the doctor stand in booking_moves: '.implode(', ', $ids));
        }

        $this->guard('');
        DB::unprepared(<<<'SQL'
            -- The CHECKs of the column go with it.
            ALTER TABLE booking_moves
                DROP CONSTRAINT booking_moves_agreed_check,
                DROP COLUMN agreed_at,
                DROP CONSTRAINT booking_moves_cause_check,
                ADD CONSTRAINT booking_moves_cause_check CHECK (cause IN ('patient','doctor_out'));
            SQL);
    }

    /**
     * booking_history_guard() word for word as 2026_12_24_012000 wrote it, with $door before its refusal.
     *
     * @param  literal-string  $door
     */
    private function guard(string $door): void
    {
        DB::unprepared(<<<SQL
            CREATE OR REPLACE FUNCTION booking_history_guard() RETURNS trigger
            LANGUAGE plpgsql AS \$\$
            BEGIN
                IF TG_OP = 'DELETE' AND coalesce(current_setting('dorodi.sample_reset', true), '') = 'on'
                   AND EXISTS (SELECT 1 FROM bookings b JOIN persons p ON p.id = b.person_id WHERE b.id = OLD.booking_id AND p.is_sample) THEN
                    RETURN OLD;
                END IF;{$door}
                RAISE EXCEPTION 'append-only table %: % refused', TG_TABLE_NAME, TG_OP USING ERRCODE = 'restrict_violation';
            END;
            \$\$;
            SQL);
    }
};
