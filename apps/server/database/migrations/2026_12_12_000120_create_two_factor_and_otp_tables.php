<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Second sign-in step and one-time codes (spec/02 M01; FR-FND-04, FR-FND-05, CR-05, RT-18, RT-50).
 * No SMS second step: it would repeat the first factor. Codes are stored only as hashes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_two_factor', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->text('method');
            $table->text('secret_enc')->nullable();
            $table->text('recovery_codes_enc')->nullable();
            $table->boolean('enabled')->default(true);
            $table->timestampTz('disabled_at', 6)->nullable();
            $table->text('disabled_reason')->nullable();
            $table->timestampTz('last_used_at', 6)->nullable();
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
        });

        Schema::create('otp_codes', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->binary('phone_hash');
            $table->text('purpose');
            $table->text('code_hash');
            $table->smallInteger('attempts')->default(0);
            $table->timestampTz('expires_at', 6);
            $table->timestampTz('consumed_at', 6)->nullable();
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE user_two_factor
                ADD CONSTRAINT user_two_factor_method_check CHECK (method IN ('totp','pin')),
                -- Beyond spec/02, same meaning: an authenticator second step without its secret could never be checked.
                ADD CONSTRAINT user_two_factor_totp_secret_check CHECK (method <> 'totp' OR secret_enc IS NOT NULL),
                -- Turning it off is recorded with when and why (spec/02: needs the current second step, audited).
                ADD CONSTRAINT user_two_factor_disabled_check CHECK (enabled OR (disabled_at IS NOT NULL AND disabled_reason IS NOT NULL));

            ALTER TABLE otp_codes
                ADD CONSTRAINT otp_codes_purpose_check CHECK (purpose IN ('sign_up','sign_in','staff_sign_in','new_device',
                    'pin_reset','phone_change_old','phone_change_new','caregiver_invite','consent_proof','assist_session')),
                ADD CONSTRAINT otp_codes_attempts_check CHECK (attempts >= 0 AND attempts <= 10),
                ADD CONSTRAINT otp_codes_phone_hash_check CHECK (octet_length(phone_hash) = 32);

            -- Q: latest code to verify; count sends in the window (FR-FND-05, also counted in Valkey).
            CREATE INDEX otp_codes_lookup_index ON otp_codes (phone_hash, purpose, created_at DESC);
            -- Q: ExpireOtpCodesJob deletes codes 24 h after expiry.
            CREATE INDEX otp_codes_expires_at_index ON otp_codes (expires_at);
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('otp_codes');
        Schema::dropIfExists('user_two_factor');
    }
};
