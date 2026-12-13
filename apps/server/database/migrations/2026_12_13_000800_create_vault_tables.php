<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * M07 health record vault, part 1 (spec/02 section 8, FR-VLT-01 to 06): vault_items, upload_sessions,
 * timeline_entries.
 * - Columns whose target lives in another WP-04 group are plain indexed uuids; the lead adds their FKs in 001100:
 *   vault_items.consult_id (consults, M05), vault_items.prescription_version_id (prescription_versions, M06), and the
 *   composite FK vault_items (consult_id, person_id) -> consults (id, person_id) of plan-WP-04 review item R9.
 * - vault_items.service_order_id points at a WP-05 table (plan-WP-04 decision 1): plain uuid with its spec index.
 * - upload_sessions.user_id is ON DELETE CASCADE as spec/02 says (a session is a 24-hour scratch row); every other
 *   FK is RESTRICT.
 * - timeline_entries.ref_id is polymorphic (plan-WP-04 decision 3): no FK. ref_type has no CHECK list: spec/02 names
 *   none, and the listeners that write the timeline (WP-14) own the set of source types.
 * Departures from spec/02 (extra guards, each tested):
 * - vault_items_person_index (person_id): the spec index is partial (status = 'active'), so a person RESTRICT check
 *   would scan for hidden and deleted items (same reason as plan-WP-03 departure 10).
 * - vault_items_deleted_check: an item is 'deleted' exactly when deleted_at is set.
 * - upload_sessions: sizes > 0; a refused session names its reason; a confirmed session names its vault item;
 *   vault_item_id is UNIQUE (one session confirms into one item, spec/02 diagram "||--o|").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vault_items', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            // Indexed by vault_items_person_index below.
            $table->foreignUuid('person_id')->constrained('persons')->restrictOnDelete();
            $table->text('kind');
            $table->text('title');
            $table->text('source');
            $table->foreignUuid('file_id')->nullable()->index()->constrained('files')->restrictOnDelete();
            // FK consults RESTRICT (and the R9 composite FK with person_id) added in 001100.
            $table->uuid('consult_id')->nullable()->index();
            // FK prescription_versions RESTRICT added in 001100.
            $table->uuid('prescription_version_id')->nullable()->index();
            // FK service_orders comes with WP-05 (plan-WP-04 decision 1).
            $table->uuid('service_order_id')->nullable()->index();
            $table->date('occurred_on');
            $table->foreignUuid('uploaded_by')->index()->constrained('users')->restrictOnDelete();
            $table->text('status');
            $table->timestampTz('deleted_at', 6)->nullable();
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
        });

        Schema::create('upload_sessions', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('user_id')->index()->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('person_id')->index()->constrained('persons')->restrictOnDelete();
            $table->bigInteger('original_size_bytes');
            $table->foreignUuid('reduced_file_id')->nullable()->index()->constrained('files')->restrictOnDelete();
            $table->bigInteger('target_bytes');
            $table->text('status');
            $table->text('refuse_reason')->nullable();
            $table->timestampTz('expires_at', 6);
            // The UNIQUE also serves the foreign key.
            $table->foreignUuid('vault_item_id')->nullable()->unique()->constrained('vault_items')->restrictOnDelete();
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
        });

        Schema::create('timeline_entries', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            // Indexed by timeline_entries_person_page_index below.
            $table->foreignUuid('person_id')->constrained('persons')->cascadeOnDelete();
            $table->timestampTz('occurred_at', 6);
            $table->text('kind');
            $table->text('ref_type');
            $table->uuid('ref_id');
            $table->text('title');
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));

            // One timeline row per source record (the listener is safe to run twice).
            $table->unique(['ref_type', 'ref_id']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE vault_items
                ADD CONSTRAINT vault_items_kind_check CHECK (kind IN
                    ('report','image','prescription','consult_note','lab_result','discharge','other')),
                ADD CONSTRAINT vault_items_source_check CHECK (source IN ('upload','consult','partner_lab','ocr','system')),
                ADD CONSTRAINT vault_items_status_check CHECK (status IN ('active','hidden','deleted')),
                ADD CONSTRAINT vault_items_deleted_check CHECK ((status = 'deleted') = (deleted_at IS NOT NULL));
            -- Q: vault list grouped by person, newest first.
            CREATE INDEX vault_items_person_list_index ON vault_items (person_id, occurred_on DESC) WHERE status = 'active';
            -- Serves the person_id foreign key for hidden and deleted items too (RESTRICT check).
            CREATE INDEX vault_items_person_index ON vault_items (person_id);

            ALTER TABLE upload_sessions
                ADD CONSTRAINT upload_sessions_status_check CHECK (status IN
                    ('received','reduced','confirmed','refused','abandoned','expired')),
                ADD CONSTRAINT upload_sessions_original_size_bytes_check CHECK (original_size_bytes > 0),
                ADD CONSTRAINT upload_sessions_target_bytes_check CHECK (target_bytes > 0),
                ADD CONSTRAINT upload_sessions_refuse_reason_check CHECK (status <> 'refused' OR refuse_reason IS NOT NULL),
                ADD CONSTRAINT upload_sessions_confirmed_check CHECK (status <> 'confirmed' OR vault_item_id IS NOT NULL);
            -- Q: expiry job for unfinished uploads.
            CREATE INDEX upload_sessions_expiry_index ON upload_sessions (expires_at) WHERE status IN ('received','reduced');

            ALTER TABLE timeline_entries
                ADD CONSTRAINT timeline_entries_kind_check CHECK (kind IN
                    ('consult','prescription','report','lab_order','observation','vaccination','note'));
            -- Q: cursor-paginated timeline (also serves the person_id foreign key).
            CREATE INDEX timeline_entries_person_page_index ON timeline_entries (person_id, occurred_at DESC, id);
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('timeline_entries');
        Schema::dropIfExists('upload_sessions');
        Schema::dropIfExists('vault_items');
    }
};
