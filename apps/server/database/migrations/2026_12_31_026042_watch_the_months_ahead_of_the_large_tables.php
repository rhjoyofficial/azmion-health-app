<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * The health page has a line for the months ahead of the large tables (finding 54), and the watch keeps and tells what it sees of every line
 * (2026_12_31_026030): the two tables of the watch take its name.
 */
return new class extends Migration
{
    private const string NEW = "'table_parts'";

    private const string BEFORE = "'web','api','reverb','livekit','egress','ai','postgres','redis','storage','queue','backup_database','backup_files',"
        ."'backup_restore','backup_deletions','database','database_log','cache','mail','realtime','calls','file_references',"
        ."'critical_alerts','film_room','film_cutter','money_night','danger_words','late_complaints','calls_look','recordings',"
        ."'instant_queue','retention','scheduler','watch','seal_lists','scanner'";

    public function up(): void
    {
        $this->names(self::BEFORE.','.self::NEW);
    }

    public function down(): void
    {
        $new = self::NEW;
        DB::unprepared("DELETE FROM service_alarms WHERE service IN ({$new});
            DELETE FROM service_checks WHERE service IN ({$new});");
        $this->names(self::BEFORE);
    }

    /** @param  literal-string  $names */
    private function names(string $names): void
    {
        DB::unprepared("ALTER TABLE service_alarms DROP CONSTRAINT service_alarms_service_check,
                ADD CONSTRAINT service_alarms_service_check CHECK (service IN ({$names}));
            ALTER TABLE service_checks DROP CONSTRAINT service_checks_service_check,
                ADD CONSTRAINT service_checks_service_check CHECK (service IN ({$names}));");
    }
};
