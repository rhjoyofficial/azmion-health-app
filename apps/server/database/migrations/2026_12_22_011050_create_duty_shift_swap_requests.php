<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Swap and give-up requests on a duty seat (plan-WP-11 decision 45).
 *
 * One open request per seat. The seat's foreign key is SET NULL, so an approved swap keeps its row when the old member
 * row goes; duty_shift_swap_requests_open_seat_check turns that same SET NULL into a refusal while the request is still
 * open: whoever removes the member closes the request first.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('duty_shift_swap_requests', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('duty_shift_id')->index()->constrained('duty_shifts')->restrictOnDelete();
            $table->foreignUuid('duty_shift_member_id')->nullable()->constrained('duty_shift_members')->nullOnDelete();
            $table->foreignUuid('requested_by')->index()->constrained('users')->restrictOnDelete();
            $table->text('kind');
            $table->text('note')->nullable();
            // The named colleague; NULL = open to any.
            $table->foreignUuid('to_doctor_id')->nullable()->index()->constrained('doctors')->restrictOnDelete();
            $table->text('colleague_answer')->nullable();
            $table->timestampTz('colleague_answered_at', 6)->nullable();
            // Who got the seat.
            $table->foreignUuid('replaced_by_doctor_id')->nullable()->index()->constrained('doctors')->restrictOnDelete();
            $table->text('status')->default('open');
            $table->foreignUuid('decided_by')->nullable()->index()->constrained('users')->restrictOnDelete();
            $table->timestampTz('decided_at', 6)->nullable();
            $table->text('decided_reason')->nullable();
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE duty_shift_swap_requests
                ADD CONSTRAINT duty_shift_swap_requests_kind_check CHECK (kind IN ('swap','give_up')),
                ADD CONSTRAINT duty_shift_swap_requests_status_check CHECK (status IN
                    ('open','approved','declined','colleague_declined','withdrawn','closed','expired')),
                ADD CONSTRAINT duty_shift_swap_requests_answer_check CHECK (colleague_answer IN ('waiting','accepted','declined')),
                ADD CONSTRAINT duty_shift_swap_requests_note_check CHECK (char_length(note) <= 500),
                ADD CONSTRAINT duty_shift_swap_requests_colleague_check CHECK (kind <> 'swap' OR to_doctor_id IS NOT NULL),
                ADD CONSTRAINT duty_shift_swap_requests_answer_pair_check CHECK ((colleague_answer IS NOT NULL) = (to_doctor_id IS NOT NULL)),
                ADD CONSTRAINT duty_shift_swap_requests_replaced_check CHECK ((status = 'approved') = (replaced_by_doctor_id IS NOT NULL)),
                ADD CONSTRAINT duty_shift_swap_requests_decided_check CHECK (
                    status NOT IN ('approved','declined','closed') OR (decided_by IS NOT NULL AND decided_at IS NOT NULL)),
                ADD CONSTRAINT duty_shift_swap_requests_reason_check CHECK (
                    status NOT IN ('declined','closed') OR decided_reason IS NOT NULL),
                ADD CONSTRAINT duty_shift_swap_requests_open_seat_check CHECK (status <> 'open' OR duty_shift_member_id IS NOT NULL);
            CREATE UNIQUE INDEX duty_shift_swap_requests_one_open_unique ON duty_shift_swap_requests (duty_shift_member_id)
                WHERE status = 'open';
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('duty_shift_swap_requests');
    }
};
