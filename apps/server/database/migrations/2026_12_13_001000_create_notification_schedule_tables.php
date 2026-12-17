<?php

declare(strict_types=1);

use App\Core\Database\Partitions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * M09 notification schedule and message log (spec/02 section 10, FR-BKG-06, FR-RX-10, FR-NTF-03, K6). Both belong to
 * the Notify tool (plan-WP-04 decision 10), which already owns notification_templates and notifications.
 * - scheduled_notifications: user_id CASCADE as spec/02 says. ref_id is polymorphic (no FK, decision 3).
 *   notification_id has no FK: notifications is partitioned and keyed by (id, created_at) (decision 3).
 * - message_logs is PARTITIONED monthly on created_at with no DEFAULT partition (decision 13, same as notifications)
 *   and carries no FK (decision 3). Not append-only: status and provider_ref change once the provider answers.
 *   TRUNCATE is refused on the parent and on every partition (the Partitions tool adds the partition trigger).
 * Departures (each tested):
 * - snoozed_from_id is ON DELETE SET NULL (an optional reference, spec/02 section 1): the retention job deletes
 *   rows 30 days after they fire, oldest first, and must not be blocked by the snooze that followed.
 * - snoozed_from_id is UNIQUE: one row is snoozed at most once (a double tap cannot make two follow-up rows);
 *   a row is not its own snooze; a snoozed row counts at least one snooze.
 * - snooze_count is also >= 0.
 * - message_logs: to_hash is a 32-byte HMAC-SHA256 blind index; the provider fits the channel
 *   (sms: log_only or sms_gateway; email: log_only, mail_catcher or smtp).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scheduled_notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('user_id')->index()->constrained('users')->cascadeOnDelete();
            $table->text('template_key');
            $table->text('ref_type');
            $table->uuid('ref_id');
            $table->timestampTz('fire_at', 6);
            $table->text('status');
            $table->smallInteger('snooze_count')->default(0);
            // UNIQUE below (one snooze per row) also serves the foreign key.
            $table->uuid('snoozed_from_id')->nullable();
            $table->uuid('notification_id')->nullable();
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
        });

        // A self reference must wait for the primary key, which Laravel adds after the table.
        Schema::table('scheduled_notifications', function (Blueprint $table): void {
            $table->foreign('snoozed_from_id')->references('id')->on('scheduled_notifications')->nullOnDelete();
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE scheduled_notifications
                ADD CONSTRAINT scheduled_notifications_status_check CHECK (status IN
                    ('pending','sent','snoozed','taken','cancelled','failed')),
                ADD CONSTRAINT scheduled_notifications_snooze_count_check CHECK (snooze_count BETWEEN 0 AND 10),
                ADD CONSTRAINT scheduled_notifications_snooze_self_check CHECK (snoozed_from_id <> id),
                ADD CONSTRAINT scheduled_notifications_snooze_chain_check CHECK (snoozed_from_id IS NULL OR snooze_count > 0),
                ADD CONSTRAINT scheduled_notifications_snoozed_from_unique UNIQUE (snoozed_from_id),
                -- One reminder per thing, template and moment: a job that schedules twice cannot send twice.
                ADD CONSTRAINT scheduled_notifications_ref_fire_unique UNIQUE (ref_type, ref_id, template_key, fire_at);

            -- Q: dispatch job every minute.
            CREATE INDEX scheduled_notifications_pending_fire_index ON scheduled_notifications (fire_at)
                WHERE status = 'pending';

            CREATE TABLE message_logs (
                id uuid NOT NULL DEFAULT uuidv7(),
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                channel text NOT NULL,
                to_hash bytea NOT NULL,
                to_masked text NOT NULL,
                template_key text NOT NULL,
                body_enc text NOT NULL,
                provider text NOT NULL,
                status text NOT NULL,
                provider_ref text NULL,
                PRIMARY KEY (id, created_at),
                CONSTRAINT message_logs_channel_check CHECK (channel IN ('sms','email')),
                CONSTRAINT message_logs_provider_check CHECK (provider IN ('log_only','mail_catcher','sms_gateway','smtp')),
                CONSTRAINT message_logs_status_check CHECK (status IN ('logged','sent','failed')),
                CONSTRAINT message_logs_to_hash_check CHECK (octet_length(to_hash) = 32),
                CONSTRAINT message_logs_provider_fits_channel_check CHECK (
                    (channel = 'sms' AND provider IN ('log_only','sms_gateway'))
                    OR (channel = 'email' AND provider IN ('log_only','mail_catcher','smtp')))
            ) PARTITION BY RANGE (created_at);

            -- Q: support looks up what was sent to a number.
            CREATE INDEX message_logs_to_hash_created_index ON message_logs (to_hash, created_at DESC);

            -- Statement triggers are not cloned to partitions; the Partitions tool gives each month its own.
            CREATE TRIGGER message_logs_no_truncate BEFORE TRUNCATE ON message_logs
                FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();
            SQL);

        // Real clock here: core.partitions.first_month through this month plus the months ahead.
        app(Partitions::class)->ensureFromFirstMonth('message_logs');
    }

    public function down(): void
    {
        // Dropping the partitioned parent drops its partitions too.
        DB::unprepared(<<<'SQL'
            DROP TABLE IF EXISTS message_logs;
            DROP TABLE IF EXISTS scheduled_notifications;
            SQL);
    }
};
