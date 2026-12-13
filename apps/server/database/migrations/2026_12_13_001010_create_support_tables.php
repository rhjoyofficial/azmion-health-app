<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * M09 trust and support (spec/02 section 10, FR-NTF-04 to 06, FR-DPT-09, FR-CALL-04, DR-17): complaints,
 * complaint_events (APPEND-ONLY), support_threads, support_messages (APPEND-ONLY), support_tasks, reviews.
 * - Every user reference has a FK to users (plan-WP-04 decision 3): RESTRICT when NOT NULL, SET NULL when nullable,
 *   also where spec/02 names none (complaint_events.by_user_id, support_messages.sender_user_id,
 *   support_tasks.assigned_to, reviews.moderated_by).
 * - consult_id (complaints, support_tasks, reviews) points at consults, built by another WP-04 group: plain indexed
 *   uuid here, the lead adds the FK in 2026_12_13_001100 (reviews.consult_id RESTRICT as spec/02 says).
 * - complaint_events and support_messages are append-only, TRUNCATE included (plan review LOW). Their parent's
 *   CASCADE therefore meets the append-only trigger: a complaint or thread with history cannot be deleted, as for
 *   bookings and booking_status_history.
 * - complaint_events: from_status NULL (the first event), to_status NOT NULL (lead decision); both use the
 *   complaints status list.
 * Departures (extra CHECKs, each tested):
 * - complaints_closed_check, support_threads_closed_check: a closed row says when it closed.
 * - support_messages_content_check: a message carries text, a file or both.
 * - reviews_rejected_check: a rejected review says why; reviews_moderated_check: an approved or rejected review says
 *   when it was moderated (moderated_by is not required: SET NULL may clear it).
 */
return new class extends Migration
{
    private const string COMPLAINT_STATUSES = "('open','acknowledged','investigating','resolved','closed','escalated')";

    public function up(): void
    {
        Schema::create('complaints', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->text('number')->unique();
            $table->foreignUuid('person_id')->nullable()->index()->constrained('persons')->restrictOnDelete();
            // Indexed by complaints_raised_by_index below.
            $table->foreignUuid('raised_by')->constrained('users')->restrictOnDelete();
            $table->text('category');
            $table->uuid('consult_id')->nullable()->index();
            $table->foreignUuid('booking_id')->nullable()->index()->constrained('bookings')->restrictOnDelete();
            $table->text('description_enc');
            $table->text('status');
            $table->foreignUuid('assigned_to')->nullable()->index()->constrained('users')->nullOnDelete();
            $table->timestampTz('due_at', 6);
            $table->text('resolution_enc')->nullable();
            $table->timestampTz('closed_at', 6)->nullable();
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));

            // Q: ops queue.
            $table->index(['status', 'due_at']);
        });

        Schema::create('complaint_events', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('complaint_id')->constrained('complaints')->cascadeOnDelete();
            $table->text('from_status')->nullable();
            $table->text('to_status');
            $table->text('note_enc')->nullable();
            $table->foreignUuid('by_user_id')->index()->constrained('users')->restrictOnDelete();
            $table->boolean('visible_to_patient');
            $table->timestampTz('at', 6);
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));

            // Q: a complaint's timeline (also serves the complaint_id foreign key).
            $table->index(['complaint_id', 'at']);
        });

        Schema::create('support_threads', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            // Indexed by support_threads_user_created_index below.
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('person_id')->nullable()->index()->constrained('persons')->restrictOnDelete();
            $table->text('kind');
            $table->text('subject')->nullable();
            $table->timestampTz('preferred_call_at', 6)->nullable();
            $table->text('status');
            $table->foreignUuid('assigned_to')->nullable()->index()->constrained('users')->nullOnDelete();
            $table->timestampTz('closed_at', 6)->nullable();
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));

            // Q: support inbox.
            $table->index(['status', 'created_at']);
        });

        Schema::create('support_messages', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('thread_id')->constrained('support_threads')->cascadeOnDelete();
            $table->foreignUuid('sender_user_id')->index()->constrained('users')->restrictOnDelete();
            $table->text('sender_side');
            $table->text('body_enc')->nullable();
            $table->foreignUuid('file_id')->nullable()->index()->constrained('files')->restrictOnDelete();
            $table->timestampTz('sent_at', 6);
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));

            // Q: a thread's messages in order (also serves the thread_id foreign key).
            $table->index(['thread_id', 'sent_at']);
        });

        Schema::create('support_tasks', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->text('kind');
            $table->foreignUuid('booking_id')->nullable()->index()->constrained('bookings')->restrictOnDelete();
            $table->uuid('consult_id')->nullable()->index();
            $table->foreignUuid('person_id')->index()->constrained('persons')->restrictOnDelete();
            $table->text('status');
            $table->foreignUuid('assigned_to')->nullable()->index()->constrained('users')->nullOnDelete();
            $table->timestampTz('due_at', 6);
            $table->text('outcome_note_enc')->nullable();
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));

            // Q: care-call and call-back queue.
            $table->index(['status', 'due_at']);
        });

        Schema::create('reviews', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            // Served by reviews_consult_side_unique below.
            $table->uuid('consult_id');
            $table->foreignUuid('author_user_id')->index()->constrained('users')->restrictOnDelete();
            $table->text('author_side');
            $table->smallInteger('rating')->nullable();
            $table->text('comment')->nullable();
            $table->text('status');
            $table->foreignUuid('moderated_by')->nullable()->index()->constrained('users')->nullOnDelete();
            $table->timestampTz('moderated_at', 6)->nullable();
            $table->text('reject_reason')->nullable();
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
        });

        $complaintStatuses = self::COMPLAINT_STATUSES;
        DB::unprepared(<<<SQL
            ALTER TABLE complaints
                ADD CONSTRAINT complaints_category_check CHECK (category IN
                    ('doctor_conduct','no_show','payment','refund','technical','privacy','prescription','other')),
                ADD CONSTRAINT complaints_status_check CHECK (status IN {$complaintStatuses}),
                ADD CONSTRAINT complaints_closed_check CHECK (status <> 'closed' OR closed_at IS NOT NULL);
            -- Q: my complaints (also serves the raised_by foreign key).
            CREATE INDEX complaints_raised_by_index ON complaints (raised_by, created_at DESC);

            ALTER TABLE complaint_events
                ADD CONSTRAINT complaint_events_from_status_check CHECK (from_status IN {$complaintStatuses}),
                ADD CONSTRAINT complaint_events_to_status_check CHECK (to_status IN {$complaintStatuses});
            CREATE TRIGGER complaint_events_append_only BEFORE UPDATE OR DELETE ON complaint_events
                FOR EACH ROW EXECUTE FUNCTION core_refuse_change();
            CREATE TRIGGER complaint_events_no_truncate BEFORE TRUNCATE ON complaint_events
                FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();

            ALTER TABLE support_threads
                ADD CONSTRAINT support_threads_kind_check CHECK (kind IN ('chat','call_back')),
                ADD CONSTRAINT support_threads_status_check CHECK (status IN ('open','waiting_user','closed')),
                ADD CONSTRAINT support_threads_closed_check CHECK (status <> 'closed' OR closed_at IS NOT NULL);
            -- Q: my support threads (also serves the user_id foreign key).
            CREATE INDEX support_threads_user_created_index ON support_threads (user_id, created_at DESC);

            ALTER TABLE support_messages
                ADD CONSTRAINT support_messages_sender_side_check CHECK (sender_side IN ('user','staff')),
                ADD CONSTRAINT support_messages_content_check CHECK (body_enc IS NOT NULL OR file_id IS NOT NULL);
            CREATE TRIGGER support_messages_append_only BEFORE UPDATE OR DELETE ON support_messages
                FOR EACH ROW EXECUTE FUNCTION core_refuse_change();
            CREATE TRIGGER support_messages_no_truncate BEFORE TRUNCATE ON support_messages
                FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();

            ALTER TABLE support_tasks
                ADD CONSTRAINT support_tasks_kind_check CHECK (kind IN
                    ('care_call','call_back','refund_follow_up','data_request_follow_up')),
                ADD CONSTRAINT support_tasks_status_check CHECK (status IN
                    ('open','in_progress','done','unreachable','cancelled'));

            ALTER TABLE reviews
                ADD CONSTRAINT reviews_author_side_check CHECK (author_side IN ('patient','doctor')),
                ADD CONSTRAINT reviews_rating_check CHECK (rating BETWEEN 1 AND 5),
                -- Only the patient side rates; a doctor's review is words only.
                ADD CONSTRAINT reviews_rating_side_check CHECK (author_side = 'patient' OR rating IS NULL),
                ADD CONSTRAINT reviews_status_check CHECK (status IN ('pending','approved','rejected')),
                ADD CONSTRAINT reviews_rejected_check CHECK (status <> 'rejected' OR reject_reason IS NOT NULL),
                ADD CONSTRAINT reviews_moderated_check CHECK (status = 'pending' OR moderated_at IS NOT NULL),
                -- One review per side per consult (also serves the consult_id index rule).
                ADD CONSTRAINT reviews_consult_side_unique UNIQUE (consult_id, author_side);
            -- Q: approval queue.
            CREATE INDEX reviews_pending_index ON reviews (status, created_at) WHERE status = 'pending';
            SQL);
    }

    public function down(): void
    {
        // Dropping a table drops its triggers; the trigger function core_refuse_change() is shared and stays.
        Schema::dropIfExists('reviews');
        Schema::dropIfExists('support_tasks');
        Schema::dropIfExists('support_messages');
        Schema::dropIfExists('support_threads');
        Schema::dropIfExists('complaint_events');
        Schema::dropIfExists('complaints');
    }
};
