<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The code that proves a yes to a consult remembers what it is a yes to: the booking, the language and the version of the text that was read
 * aloud (plan-WP-24 decision 25). A code with the purpose `consent_proof` was never sent before this part, so no row has to change.
 */
return new class extends Migration
{
    private const string UUID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

    public function up(): void
    {
        $uuid = self::UUID;
        DB::unprepared(<<<SQL
            ALTER TABLE otp_codes
                DROP CONSTRAINT otp_codes_asks_for_check,
                ADD CONSTRAINT otp_codes_asks_for_check CHECK (
                    asks_for IS NULL OR (asked_by_user_id IS NOT NULL AND (
                        (purpose = 'sign_up' AND asks_for IN ('register','family'))
                        OR (purpose = 'consent_proof' AND asks_for ~ '^consult:{$uuid}:(bn|en):[1-9][0-9]{0,8}$'))));
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            UPDATE otp_codes SET asks_for = NULL WHERE purpose = 'consent_proof';
            ALTER TABLE otp_codes
                DROP CONSTRAINT otp_codes_asks_for_check,
                ADD CONSTRAINT otp_codes_asks_for_check CHECK (
                    asks_for IS NULL OR (asks_for IN ('register','family') AND purpose = 'sign_up' AND asked_by_user_id IS NOT NULL));
            SQL);
    }
};
