<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * plan-WP-07 departure B-A2: every phone code names the audience it was sent for, and is checked only on a surface of
 * that audience (patient: patient web and app; doctor: console and doctor app; staff: the admin panel for staff and
 * partner accounts). Without it a code sent for one surface could pass on another with the same purpose.
 * A code written before this column has no known audience: it is marked used (codes live 5 minutes; the person asks
 * again) and given an audience only to satisfy NOT NULL. A SchemaColumns departure. Reversible.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE otp_codes ADD COLUMN audience text NULL;
            UPDATE otp_codes SET
                audience = CASE WHEN purpose IN ('sign_up', 'sign_in', 'pin_reset') THEN 'patient' ELSE 'staff' END,
                consumed_at = COALESCE(consumed_at, now());
            ALTER TABLE otp_codes
                ALTER COLUMN audience SET NOT NULL,
                ADD CONSTRAINT otp_codes_audience_check CHECK (audience IN ('patient', 'doctor', 'staff'));
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE otp_codes DROP CONSTRAINT otp_codes_audience_check, DROP COLUMN audience;
            SQL);
    }
};
