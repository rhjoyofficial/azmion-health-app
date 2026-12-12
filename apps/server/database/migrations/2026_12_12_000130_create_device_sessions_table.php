<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * One row per signed-in app install or browser (spec/02 M01, FR-ACC-13, FR-ACC-16). The API token table gets
 * device_session_id, so removing a device removes its tokens (spec/02: "revoking a device revokes its tokens").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('device_sessions', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->text('app');
            $table->text('platform');
            $table->binary('device_fingerprint_hash')->nullable();
            $table->text('device_name')->nullable();
            $table->text('push_token_enc')->nullable();
            $table->text('voip_token_enc')->nullable();
            $table->timestampTz('trusted_at', 6)->nullable();
            $table->timestampTz('last_seen_at', 6);
            $table->ipAddress('ip_last')->nullable();
            $table->timestampTz('revoked_at', 6)->nullable();
            $table->foreignUuid('revoked_by')->nullable()->index()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE device_sessions
                ADD CONSTRAINT device_sessions_app_check CHECK (app IN ('patient_app','doctor_app','web')),
                ADD CONSTRAINT device_sessions_platform_check CHECK (platform IN ('android','ios','web')),
                -- Beyond spec/02, same meaning: the web app runs only on the web platform, the phone apps never on it.
                ADD CONSTRAINT device_sessions_app_platform_check CHECK ((app = 'web') = (platform = 'web'));

            -- Q: "devices logged in" list.
            CREATE INDEX device_sessions_user_active_index ON device_sessions (user_id) WHERE revoked_at IS NULL;
            -- Q: accounts per device (fraud scan, FR-FND-12).
            CREATE INDEX device_sessions_fingerprint_index ON device_sessions (device_fingerprint_hash);
            SQL);

        Schema::table('personal_access_tokens', function (Blueprint $table): void {
            $table->foreignUuid('device_session_id')->nullable()->index()->constrained('device_sessions')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('personal_access_tokens', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('device_session_id');
        });
        Schema::dropIfExists('device_sessions');
    }
};
