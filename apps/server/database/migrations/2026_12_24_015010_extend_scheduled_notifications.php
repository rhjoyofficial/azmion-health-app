<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Planned notices (plan-WP-15 "Database first", 015010; F6).
 *
 * - The rule "one reminder per thing and moment" left out the login: of two parents only one could be reminded.
 * - person_id: whom the reminder is about. It goes with that person (CASCADE), as it goes with its login.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE scheduled_notifications
                ADD COLUMN person_id uuid NULL,
                ADD CONSTRAINT scheduled_notifications_person_id_foreign FOREIGN KEY (person_id) REFERENCES persons (id) ON DELETE CASCADE,
                DROP CONSTRAINT scheduled_notifications_ref_fire_unique,
                ADD CONSTRAINT scheduled_notifications_ref_fire_user_unique UNIQUE (ref_type, ref_id, template_key, fire_at, user_id);
            CREATE INDEX scheduled_notifications_person_id_index ON scheduled_notifications (person_id);
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DO $$
            DECLARE held bigint;
            BEGIN
                SELECT count(*) INTO held FROM (SELECT 1 FROM scheduled_notifications
                 GROUP BY ref_type, ref_id, template_key, fire_at HAVING count(*) > 1) twice;
                IF held > 0 THEN
                    RAISE EXCEPTION 'way back refused: % reminder(s) of more than one login', held;
                END IF;
            END $$;
            ALTER TABLE scheduled_notifications
                DROP CONSTRAINT scheduled_notifications_ref_fire_user_unique,
                DROP COLUMN person_id,
                ADD CONSTRAINT scheduled_notifications_ref_fire_unique UNIQUE (ref_type, ref_id, template_key, fire_at);
            SQL);
    }
};
