<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * M04 a referral waits for the patient, and not for ever (plan-WP-12 decision 43, "Database first").
 *
 * - expires_at: until when the patient may answer and book (`referral.valid_days` on the day it was proposed). A row of before gets
 *   30 days from its first day. decided_at: when the patient said yes or no.
 * - One open referral of a kind per consult: a double click makes one.
 * - Nobody is sent on without the yes of the patient: an agreed or a booked one names its consent.
 *
 * And one index of M02 for the daily look at staff logins without a phone number (StaffWithoutNumberJob of Foundation): it holds
 * only those, so it stays as good as empty while everybody has a number.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->stopOn(
            "SELECT r.id FROM referrals r WHERE r.status IN ('proposed','patient_consented') AND EXISTS (SELECT 1 FROM referrals o
              WHERE o.status IN ('proposed','patient_consented') AND o.id <> r.id AND o.from_consult_id = r.from_consult_id AND o.kind = r.kind) ORDER BY r.id",
            'a consult has two open referrals of one kind',
        );
        $this->stopOn(
            "SELECT id FROM referrals WHERE status IN ('patient_consented','booked') AND consent_record_id IS NULL ORDER BY id",
            'a referral was agreed to without a consent',
        );

        DB::unprepared(<<<'SQL'
            ALTER TABLE referrals ADD COLUMN expires_at timestamptz(6) NULL, ADD COLUMN decided_at timestamptz(6) NULL;
            UPDATE referrals SET expires_at = created_at + interval '30 days';
            ALTER TABLE referrals
                ALTER COLUMN expires_at SET NOT NULL,
                ADD CONSTRAINT referrals_agreed_check CHECK (status NOT IN ('patient_consented','booked') OR consent_record_id IS NOT NULL);

            -- Q: open referrals whose time is over (ExpireReferrals).
            CREATE INDEX referrals_open_expiry_index ON referrals (expires_at) WHERE status IN ('proposed','patient_consented');
            CREATE UNIQUE INDEX referrals_one_open_unique ON referrals (from_consult_id, kind) WHERE status IN ('proposed','patient_consented');

            -- Q: staff logins without a phone number, once a day.
            CREATE INDEX users_staff_without_number_index ON users (id) WHERE account_kind = 'staff' AND phone_hash IS NULL;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP INDEX users_staff_without_number_index;
            DROP INDEX referrals_one_open_unique;
            DROP INDEX referrals_open_expiry_index;
            ALTER TABLE referrals DROP CONSTRAINT referrals_agreed_check, DROP COLUMN decided_at, DROP COLUMN expires_at;
            SQL);
    }

    /** Stops the migration, naming the rows it cannot bring into the rule: it never guesses which one to keep. */
    private function stopOn(string $sql, string $why): void
    {
        $ids = array_column(DB::select($sql), 'id');
        if ($ids !== []) {
            throw new RuntimeException(sprintf('2026_12_30_012050 stops: %s. %d row(s): %s. On a local database run migrate:fresh.', $why, count($ids), implode(', ', $ids)));
        }
    }
};
