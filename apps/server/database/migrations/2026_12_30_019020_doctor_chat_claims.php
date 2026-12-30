<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * The inbox of the chats (plan-WP-19 decision 24, FR-DPT-07): on which shift a chat was taken, so that it goes back when the shift is
 * over, and why somebody gave it back. A chat that waits belongs to nobody; doctor_chats_guard lets it go back from `assigned`.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE doctor_chats
                ADD COLUMN claimed_shift_id uuid NULL,
                -- Encrypted by the model: whoever types a reason may name an illness.
                ADD COLUMN release_reason text NULL,
                ADD CONSTRAINT doctor_chats_claimed_shift_id_foreign FOREIGN KEY (claimed_shift_id) REFERENCES duty_shifts (id) ON DELETE RESTRICT,
                ADD CONSTRAINT doctor_chats_waiting_check CHECK (status <> 'waiting'
                    OR (assigned_doctor_id IS NULL AND assigned_at IS NULL AND claimed_shift_id IS NULL));
            -- Q: the chats of a shift that is over; also serves the foreign key.
            CREATE INDEX doctor_chats_claimed_shift_id_index ON doctor_chats (claimed_shift_id) WHERE claimed_shift_id IS NOT NULL;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP INDEX doctor_chats_claimed_shift_id_index;
            ALTER TABLE doctor_chats
                DROP CONSTRAINT doctor_chats_waiting_check,
                DROP CONSTRAINT doctor_chats_claimed_shift_id_foreign,
                DROP COLUMN claimed_shift_id,
                DROP COLUMN release_reason;
            SQL);
    }
};
