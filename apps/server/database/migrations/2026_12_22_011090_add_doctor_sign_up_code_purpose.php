<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * plan-WP-11 decision 5 (CR-11-23): otp_codes takes the server-only purpose doctor_sign_up, the code of the public doctor
 * sign-up. The eleven purposes before it stay: the ten of main and phone_move_new of 2026_12_22_003080.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE otp_codes
                DROP CONSTRAINT otp_codes_purpose_check,
                ADD CONSTRAINT otp_codes_purpose_check CHECK (purpose IN ('sign_up','sign_in','staff_sign_in','new_device',
                    'pin_reset','phone_change_old','phone_change_new','caregiver_invite','consent_proof','assist_session',
                    'phone_move_new','doctor_sign_up'));
            SQL);
    }

    public function down(): void
    {
        // A code lives for minutes; one of the purpose that goes cannot meet the older list.
        DB::unprepared(<<<'SQL'
            DELETE FROM otp_codes WHERE purpose = 'doctor_sign_up';
            ALTER TABLE otp_codes
                DROP CONSTRAINT otp_codes_purpose_check,
                ADD CONSTRAINT otp_codes_purpose_check CHECK (purpose IN ('sign_up','sign_in','staff_sign_in','new_device',
                    'pin_reset','phone_change_old','phone_change_new','caregiver_invite','consent_proof','assist_session',
                    'phone_move_new'));
            SQL);
    }
};
