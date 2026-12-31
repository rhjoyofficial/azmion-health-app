<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * WP-24b (plan-WP-24 decisions 18 and 19): three indexes, no data. The id is the second column, so the next page of rows of one moment is
 * found in the index too. PostgreSQL gives every month of the log, also a later one, an index of its own.
 *
 * They are built in one go: the log takes no writing meanwhile, and then the app does nothing that it writes down. On a log with millions
 * of rows, each month is indexed CONCURRENTLY first and attached afterwards.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            -- Q: the newest rows of a time.
            CREATE INDEX audit_logs_time_index ON audit_logs (occurred_at DESC, id DESC);
            -- Q: the newest rows of one action.
            CREATE INDEX audit_logs_action_index ON audit_logs (action, occurred_at DESC, id DESC);
            -- Q: who of the office looked at recordings in a month. Patients and doctors, who watch far more, are not in it.
            CREATE INDEX recording_access_logs_office_index ON recording_access_logs (started_at) WHERE purpose NOT IN ('patient_replay', 'consult_doctor');
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP INDEX recording_access_logs_office_index;
            DROP INDEX audit_logs_action_index;
            DROP INDEX audit_logs_time_index;
            SQL);
    }
};
