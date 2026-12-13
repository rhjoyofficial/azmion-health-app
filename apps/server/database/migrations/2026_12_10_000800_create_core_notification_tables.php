<?php

declare(strict_types=1);

use App\Core\Database\Partitions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * notification_templates and notifications (spec/02 section 10, FR-NTF-01..03). Written by App\Core\Notify only.
 * scheduled_notifications and message_logs belong to the Notifications module (M09) and come with it.
 *
 * notifications is PARTITIONED monthly on created_at with no DEFAULT partition (same reason as audit_logs).
 * It is NOT append-only: read_at and the delivery columns change after the insert.
 *
 * One column beyond spec/02: notifications.delivered_channels, the channels already handled (sent or skipped).
 * The delivery job reads it under a row lock and exits when its channel is there, so a retried or duplicated job
 * never sends twice. spec/02 has push_status only, which cannot say whether SMS or email went out.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE notification_templates (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                key text NOT NULL,
                channel text NOT NULL,
                locale text NOT NULL,
                version integer NOT NULL,
                title text NULL,
                body text NOT NULL,
                status text NOT NULL,
                edited_by uuid NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT notification_templates_key_check CHECK (key ~ '^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$'),
                CONSTRAINT notification_templates_channel_check CHECK (channel IN ('push','sms','email','in_app')),
                CONSTRAINT notification_templates_locale_check CHECK (locale IN ('bn','en')),
                CONSTRAINT notification_templates_status_check CHECK (status IN ('draft','published','retired')),
                CONSTRAINT notification_templates_version_check CHECK (version > 0),
                CONSTRAINT notification_templates_body_check CHECK (char_length(btrim(body)) > 0),
                CONSTRAINT notification_templates_version_unique UNIQUE (key, channel, locale, version)
            );

            -- At most one published version per key, channel and language: the one the Notifier sends.
            CREATE UNIQUE INDEX notification_templates_one_published
                ON notification_templates (key, channel, locale) WHERE status = 'published';

            -- Sent notifications pin a template version, so a published version is frozen: it may only be retired,
            -- a retired one never changes, and only a draft may be deleted ("never deleted", spec/02).
            CREATE OR REPLACE FUNCTION core_notification_templates_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    IF OLD.status <> 'draft' THEN
                        RAISE EXCEPTION 'notification template %: a % version is never deleted', OLD.id, OLD.status
                            USING ERRCODE = 'restrict_violation';
                    END IF;
                    RETURN OLD;
                END IF;

                IF OLD.status = 'retired' AND (to_jsonb(NEW) - 'updated_at') <> (to_jsonb(OLD) - 'updated_at') THEN
                    RAISE EXCEPTION 'notification template %: a retired version never changes', OLD.id
                        USING ERRCODE = 'restrict_violation';
                END IF;

                IF OLD.status = 'published'
                    AND (NEW.status NOT IN ('published','retired')
                        OR (to_jsonb(NEW) - 'status' - 'updated_at') <> (to_jsonb(OLD) - 'status' - 'updated_at')) THEN
                    RAISE EXCEPTION 'notification template %: a published version is frozen (only published to retired)', OLD.id
                        USING ERRCODE = 'restrict_violation';
                END IF;

                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER notification_templates_guard BEFORE UPDATE OR DELETE ON notification_templates
                FOR EACH ROW EXECUTE FUNCTION core_notification_templates_guard();

            CREATE TABLE notifications (
                id uuid NOT NULL DEFAULT uuidv7(),
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                user_id uuid NOT NULL,
                person_id uuid NULL,
                template_key text NOT NULL,
                template_version integer NOT NULL,
                channels text[] NOT NULL,
                delivered_channels text[] NOT NULL DEFAULT '{}',
                title text NULL,
                body_enc text NOT NULL,
                data jsonb NOT NULL,
                push_status text NULL,
                read_at timestamptz NULL,
                PRIMARY KEY (id, created_at),
                CONSTRAINT notifications_channels_check CHECK (
                    cardinality(channels) > 0 AND channels <@ ARRAY['push','sms','email','in_app']::text[]),
                CONSTRAINT notifications_delivered_channels_check CHECK (delivered_channels <@ channels),
                CONSTRAINT notifications_template_version_check CHECK (template_version > 0),
                CONSTRAINT notifications_data_check CHECK (jsonb_typeof(data) = 'object'),
                CONSTRAINT notifications_push_status_check CHECK (push_status IN ('queued','sent','failed','skipped')),
                -- push_status is there exactly when push was asked for.
                CONSTRAINT notifications_push_status_present_check CHECK ((push_status IS NOT NULL) = ('push' = ANY (channels)))
            ) PARTITION BY RANGE (created_at);

            CREATE INDEX notifications_user_created_index ON notifications (user_id, created_at DESC);
            CREATE INDEX notifications_unread_index ON notifications (user_id) WHERE read_at IS NULL;

            -- Not append-only (read_at, delivery), but never emptied at once: retention deletes rows or drops a
            -- whole month. Each partition gets the same trigger from the Partitions tool (statement triggers are
            -- not cloned to partitions).
            CREATE TRIGGER notifications_no_truncate BEFORE TRUNCATE ON notifications
                FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();
            SQL);

        // Real clock here: core.partitions.first_month through this month plus the months ahead.
        app(Partitions::class)->ensureFromFirstMonth('notifications');
    }

    public function down(): void
    {
        // Dropping the partitioned parent drops its partitions too.
        DB::unprepared(<<<'SQL'
            DROP TABLE IF EXISTS notifications;
            DROP TABLE IF EXISTS notification_templates;
            DROP FUNCTION IF EXISTS core_notification_templates_guard();
            SQL);
    }
};
