<?php

declare(strict_types=1);

use App\Core\Database\RowVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * staff_profiles (plan-WP-09 decision 35): the work name, title and BMDC number of a staff or partner account.
 * Not encrypted (a work name the screens and audit trails need, like persons.display_name; not health data).
 *
 * - Only for `staff` and `partner` accounts (the kind is read under FOR SHARE, so a kind change in flight waits).
 * - The BMDC number of a sample account starts with SAMPLE- (the shape of doctors_sample_bmdc_check; written in the
 *   trigger because the flag lives on users).
 * - The row version is held by the database from the start, whole row (decision 53). The table has no `id`:
 *   ETag calls name `key: 'user_id'`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff_profiles', function (Blueprint $table): void {
            $table->foreignUuid('user_id')->primary()->constrained('users')->restrictOnDelete();
            $table->text('display_name');
            $table->text('title')->nullable();
            $table->text('bmdc_number')->nullable();
            $table->foreignUuid('created_by')->index()->constrained('users')->restrictOnDelete();
            $table->foreignUuid('updated_by')->index()->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE staff_profiles
                ADD CONSTRAINT staff_profiles_display_name_check CHECK (
                    display_name = btrim(display_name) AND char_length(display_name) BETWEEN 2 AND 80),
                ADD CONSTRAINT staff_profiles_title_check CHECK (title IS NULL OR char_length(title) <= 80),
                ADD CONSTRAINT staff_profiles_bmdc_number_check CHECK (bmdc_number IS NULL OR bmdc_number ~ '^[A-Z0-9-]{3,20}$');

            CREATE OR REPLACE FUNCTION staff_profiles_kind_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                user_kind text;
                user_sample boolean;
            BEGIN
                SELECT account_kind, is_sample INTO user_kind, user_sample FROM users WHERE id = NEW.user_id FOR SHARE;
                IF NOT FOUND THEN
                    RETURN NEW; -- the foreign key reports a missing user
                END IF;
                IF user_kind NOT IN ('staff', 'partner') THEN
                    RAISE EXCEPTION 'staff_profiles_kind_guard: user % is a % account; a staff profile is for staff and partner accounts', NEW.user_id, user_kind
                        USING ERRCODE = 'check_violation';
                END IF;
                IF user_sample AND NEW.bmdc_number IS NOT NULL AND NEW.bmdc_number NOT LIKE 'SAMPLE-%' THEN
                    RAISE EXCEPTION 'staff_profiles_kind_guard: the BMDC number of sample user % must start with SAMPLE-', NEW.user_id
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER staff_profiles_kind_guard BEFORE INSERT OR UPDATE OF user_id, bmdc_number ON staff_profiles
                FOR EACH ROW EXECUTE FUNCTION staff_profiles_kind_guard();
            SQL);

        RowVersion::guard('staff_profiles');
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_profiles');
        DB::unprepared('DROP FUNCTION IF EXISTS staff_profiles_kind_guard()');
    }
};
