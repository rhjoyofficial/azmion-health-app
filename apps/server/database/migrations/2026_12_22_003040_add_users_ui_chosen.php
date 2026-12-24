<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * plan-WP-08 decision 10: which display choices the person really chose. The four columns are NOT NULL with defaults,
 * so without this marker a default `latin` would beat the surface setting `lang.digits` for everyone (WP-06 R1).
 * UiPreferences reads a column only when its name is in ui_chosen.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE users
                ADD COLUMN ui_chosen text[] NOT NULL DEFAULT '{}',
                ADD CONSTRAINT users_ui_chosen_check CHECK (ui_chosen <@ ARRAY['locale','digits','low_data_mode','large_text']::text[]);
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('ALTER TABLE users DROP CONSTRAINT IF EXISTS users_ui_chosen_check, DROP COLUMN IF EXISTS ui_chosen');
    }
};
