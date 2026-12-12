<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * M03 schedules and slots (spec/02 section 4, FR-DOC-04, FR-BKG-02, FR-BKG-04).
 * Double-booking guard 1 lives here: one doctor never has two overlapping live slots (EXCLUDE on the generated
 * `during` range, btree_gist, F6). Guard 2 (one live booking per slot) and the slots.booking_id FK come with
 * the bookings table (2026_12_12_0004xx); booking_id is a plain indexed uuid until then.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('schedule_templates', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('doctor_id')->constrained('doctors')->cascadeOnDelete();
            $table->smallInteger('weekday');
            // Asia/Dhaka wall-clock times; slot generation converts to UTC.
            $table->time('start_time');
            $table->time('end_time');
            $table->smallInteger('slot_minutes');
            $table->rawColumn('modes', 'text[]');
            $table->foreignUuid('speciality_id')->nullable()->index()->constrained('specialities')->restrictOnDelete();
            $table->date('valid_from');
            $table->date('valid_to')->nullable();
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));

            // Q: a doctor's weekly plan (also serves the doctor_id foreign key).
            $table->index(['doctor_id', 'weekday']);
        });

        Schema::create('schedule_exceptions', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('doctor_id')->constrained('doctors')->cascadeOnDelete();
            $table->text('kind');
            $table->timestampTz('starts_at', 6);
            $table->timestampTz('ends_at', 6);
            $table->text('note')->nullable();
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));

            // Q: a doctor's leave and breaks in a window (also serves the doctor_id foreign key).
            $table->index(['doctor_id', 'starts_at']);
        });

        Schema::create('slots', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('doctor_id')->constrained('doctors')->restrictOnDelete();
            $table->timestampTz('starts_at', 6);
            $table->timestampTz('ends_at', 6);
            // Written by PostgreSQL only; a write from the app is refused.
            $table->rawColumn('during', 'tstzrange')->storedAs("tstzrange(starts_at, ends_at, '[)')");
            $table->rawColumn('modes', 'text[]');
            $table->text('status');
            $table->timestampTz('hold_expires_at', 6)->nullable();
            // FK bookings SET NULL is added by the bookings migration (the tables point at each other).
            $table->uuid('booking_id')->nullable()->index();
            $table->foreignUuid('generated_from_template_id')->nullable()->index()
                ->constrained('schedule_templates')->nullOnDelete();
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE schedule_templates
                ADD CONSTRAINT schedule_templates_weekday_check CHECK (weekday BETWEEN 1 AND 7),
                ADD CONSTRAINT schedule_templates_times_check CHECK (end_time > start_time),
                ADD CONSTRAINT schedule_templates_slot_minutes_check CHECK (slot_minutes BETWEEN 5 AND 120),
                ADD CONSTRAINT schedule_templates_modes_check CHECK (
                    cardinality(modes) > 0 AND modes <@ ARRAY['video','audio']::text[]),
                ADD CONSTRAINT schedule_templates_valid_to_check CHECK (valid_to IS NULL OR valid_to >= valid_from);

            ALTER TABLE schedule_exceptions
                ADD CONSTRAINT schedule_exceptions_kind_check CHECK (kind IN ('leave','break','extra_hours','blocked')),
                ADD CONSTRAINT schedule_exceptions_times_check CHECK (ends_at > starts_at);

            ALTER TABLE slots
                ADD CONSTRAINT slots_times_check CHECK (ends_at > starts_at),
                ADD CONSTRAINT slots_modes_check CHECK (cardinality(modes) > 0 AND modes <@ ARRAY['video','audio']::text[]),
                ADD CONSTRAINT slots_status_check CHECK (status IN ('open','held','booked','blocked','void')),
                ADD CONSTRAINT slots_hold_expiry_check CHECK (status <> 'held' OR hold_expires_at IS NOT NULL),
                -- No double booking, guard 1: one doctor never has two overlapping live slots (F6).
                ADD CONSTRAINT slots_doctor_overlap_excl EXCLUDE USING gist (doctor_id WITH =, during WITH &&)
                    WHERE (status <> 'void');
            -- Q: next free time per doctor, directory sort by soonest (FR-BKG-01); also serves the doctor_id foreign key.
            CREATE INDEX slots_open_index ON slots (doctor_id, starts_at) WHERE status = 'open';
            -- Q: hold release job.
            CREATE INDEX slots_hold_expiry_index ON slots (hold_expires_at) WHERE status = 'held';
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('slots');
        Schema::dropIfExists('schedule_exceptions');
        Schema::dropIfExists('schedule_templates');
    }
};
