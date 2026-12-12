<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * M02 "who may see what" (spec/02 section 3, FR-ACC-10, FR-VLT-04, FR-DPT-02): access_grants, privacy_rules.
 * access_grants.grantee_id (users.id or doctors.id) and privacy_rules.item_id point at more than one table, so
 * they have no FK by design; the Action checks them (plan-WP-03 decision 1).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('access_grants', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            // Q: "who can see my data" screen.
            $table->foreignUuid('person_id')->index()->constrained('persons')->restrictOnDelete();
            $table->text('grantee_type');
            $table->uuid('grantee_id');
            $table->text('scope');
            $table->text('item_type')->nullable();
            $table->uuid('item_id')->nullable();
            $table->timestampTz('valid_from', 6);
            $table->timestampTz('valid_until', 6)->nullable();
            $table->foreignUuid('granted_by')->index()->constrained('users')->restrictOnDelete();
            $table->timestampTz('revoked_at', 6)->nullable();
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
        });

        Schema::create('privacy_rules', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('person_id')->constrained('persons')->cascadeOnDelete();
            $table->text('item_type');
            $table->uuid('item_id');
            // NULL = hidden from every other family adult.
            $table->foreignUuid('hidden_from_user_id')->nullable()->index()->constrained('users')->cascadeOnDelete();
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE access_grants
                ADD CONSTRAINT access_grants_grantee_type_check CHECK (grantee_type IN ('user','doctor')),
                ADD CONSTRAINT access_grants_scope_check CHECK (scope IN ('profile','bookings','consults','prescriptions',
                    'vault_all','vault_item','payments','act_for','consult_on_behalf')),
                ADD CONSTRAINT access_grants_doctor_valid_until_check CHECK (grantee_type <> 'doctor' OR valid_until IS NOT NULL),
                ADD CONSTRAINT access_grants_item_pair_check CHECK ((item_type IS NULL) = (item_id IS NULL)),
                ADD CONSTRAINT access_grants_vault_item_check CHECK ((scope = 'vault_item') = (item_id IS NOT NULL)),
                ADD CONSTRAINT access_grants_window_check CHECK (valid_until IS NULL OR valid_until > valid_from);
            -- Q: Policy check "may this doctor see this item".
            CREATE INDEX access_grants_grantee_active_index ON access_grants (grantee_type, grantee_id, person_id)
                WHERE revoked_at IS NULL;

            CREATE UNIQUE INDEX privacy_rules_unique ON privacy_rules (person_id, item_type, item_id, hidden_from_user_id)
                NULLS NOT DISTINCT;
            -- Q: is this item hidden, and from whom.
            CREATE INDEX privacy_rules_item_index ON privacy_rules (item_type, item_id);
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('privacy_rules');
        Schema::dropIfExists('access_grants');
    }
};
