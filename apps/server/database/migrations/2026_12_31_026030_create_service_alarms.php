<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The watch (FR-FND-07, plan-WP-26 part 26g).
 * - service_alarms: one row from the first red look at a service to the last; one open alarm for each service.
 * - service_alarm_notices: who was told, which way, and how it went. A phone stands here by its mask alone.
 * - service_checks: every line of the health page is watched, so their names are known here, too.
 */
return new class extends Migration
{
    private const string BEFORE = "'web','api','reverb','livekit','egress','ai','postgres','redis','storage','queue','backup_database','backup_files','backup_restore','backup_deletions'";

    private const string NEW = "'database','database_log','cache','mail','realtime','calls','file_references','critical_alerts','film_room','film_cutter','money_night','danger_words','late_complaints','calls_look','recordings','instant_queue','retention','scheduler','watch'";

    public function up(): void
    {
        Schema::create('service_alarms', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->text('service');
            $table->text('detail')->nullable();
            $table->timestampTz('started_at', 6);
            $table->timestampTz('told_at', 6)->nullable();
            $table->timestampTz('ended_at', 6)->nullable();
            $table->timestampTz('seen_at', 6)->nullable();
            $table->foreignUuid('seen_by')->nullable()->index()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
        });
        Schema::create('service_alarm_notices', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('service_alarm_id')->index()->constrained('service_alarms')->cascadeOnDelete();
            $table->text('what');
            $table->text('way');
            $table->text('outcome');
            $table->foreignUuid('user_id')->nullable()->index()->constrained('users')->nullOnDelete();
            $table->text('phone_mask')->nullable();
            $table->timestampTz('told_at', 6);
        });

        $names = self::BEFORE.','.self::NEW;
        DB::unprepared(<<<SQL
            ALTER TABLE service_alarms
                ADD CONSTRAINT service_alarms_service_check CHECK (service IN ({$names})),
                ADD CONSTRAINT service_alarms_ended_check CHECK (ended_at >= started_at),
                ADD CONSTRAINT service_alarms_seen_check CHECK (seen_by IS NULL OR seen_at IS NOT NULL);
            CREATE UNIQUE INDEX service_alarms_one_open_unique ON service_alarms (service) WHERE ended_at IS NULL;
            -- Q: the history of the page, and when a service was told the last time.
            CREATE INDEX service_alarms_started_index ON service_alarms (started_at DESC, id DESC);
            CREATE INDEX service_alarms_told_index ON service_alarms (service, told_at DESC);

            ALTER TABLE service_alarm_notices
                ADD CONSTRAINT service_alarm_notices_what_check CHECK (what IN ('red','well')),
                ADD CONSTRAINT service_alarm_notices_way_check CHECK (way IN ('app','mail','sms')),
                ADD CONSTRAINT service_alarm_notices_outcome_check CHECK (outcome ~ '^[a-z]{3,20}$'),
                ADD CONSTRAINT service_alarm_notices_phone_check CHECK ((way = 'sms') = (phone_mask IS NOT NULL));

            ALTER TABLE service_checks DROP CONSTRAINT service_checks_service_check,
                ADD CONSTRAINT service_checks_service_check CHECK (service IN ({$names}));
            SQL);
    }

    public function down(): void
    {
        $before = self::BEFORE;
        $new = self::NEW;
        DB::unprepared(<<<SQL
            DROP TABLE service_alarm_notices;
            DROP TABLE service_alarms;
            DELETE FROM service_checks WHERE service IN ({$new});
            ALTER TABLE service_checks DROP CONSTRAINT service_checks_service_check,
                ADD CONSTRAINT service_checks_service_check CHECK (service IN ({$before}));
            SQL);
    }
};
