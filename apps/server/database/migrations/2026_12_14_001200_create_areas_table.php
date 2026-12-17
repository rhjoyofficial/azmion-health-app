<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * areas (spec/02 M11, FHIR Location; BR-14, FR-ADM-04), built by the lead before the WP-05 groups because five
 * tables point at it (plan-WP-05 decision 2 as amended by review R13).
 *
 * - A country has no parent; every other area has a parent exactly one level up
 *   (country > division > district > upazila > union): CHECK areas_parent_check and core_areas_guard().
 * - level, parent_id and code never change after insert (a moved or re-levelled area is a new row). Because they are
 *   immutable, no lock is needed when another table checks an area's level (R13: no lock-only guard).
 * - The four pending area FKs of WP-03 and WP-04 (RESTRICT), each with core_area_level_guard(column, level):
 *   persons.upazila_id, bookings.upazila_id and hospitals.upazila_id name an upazila; helplines.area_id names an area
 *   of the level its `scope` says (district or upazila; a national helpline has no area, helplines_scope_area_check).
 *   partners.upazila_id (WP-05 group services) attaches the same guard in its own migration.
 *
 * core_area_level_guard() arguments: TG_ARGV[0] = the column that holds the area id; TG_ARGV[1] = the level the area
 * must have, or `column:<name>` = the column of the same row that holds that level. A NULL area passes (the column's
 * own NULL rule decides); a missing area passes too, so the foreign key reports it.
 */
return new class extends Migration
{
    /** table => [area column, required level, extra column whose change re-runs the check] */
    private const array AREA_COLUMNS = [
        'persons' => ['upazila_id', 'upazila', null],
        'bookings' => ['upazila_id', 'upazila', null],
        'hospitals' => ['upazila_id', 'upazila', null],
        'helplines' => ['area_id', 'column:scope', 'scope'],
    ];

    public function up(): void
    {
        Schema::create('areas', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->uuid('parent_id')->nullable()->index();
            $table->text('level');
            $table->text('code')->unique();
            $table->text('name_en');
            $table->text('name_bn');
            $table->boolean('in_coverage')->default(false);
            $table->smallInteger('sort');
            $table->timestampTz('created_at', 6)->default(DB::raw('now()'));
            $table->timestampTz('updated_at', 6)->default(DB::raw('now()'));

            $table->index(['level', 'in_coverage']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE areas
                ADD CONSTRAINT areas_parent_id_foreign FOREIGN KEY (parent_id) REFERENCES areas (id) ON DELETE RESTRICT,
                ADD CONSTRAINT areas_level_check CHECK (level IN ('country','division','district','upazila','union')),
                ADD CONSTRAINT areas_parent_check CHECK ((level = 'country') = (parent_id IS NULL)),
                ADD CONSTRAINT areas_code_check CHECK (btrim(code) <> '');

            CREATE OR REPLACE FUNCTION core_area_level_rank(area_level text) RETURNS integer
            LANGUAGE sql IMMUTABLE AS $$
                SELECT array_position(ARRAY['country','division','district','upazila','union']::text[], area_level)
            $$;

            CREATE OR REPLACE FUNCTION core_areas_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                parent_level text;
            BEGIN
                IF TG_OP = 'UPDATE' THEN
                    IF (NEW.level, NEW.parent_id, NEW.code) IS DISTINCT FROM (OLD.level, OLD.parent_id, OLD.code) THEN
                        RAISE EXCEPTION 'areas: level, parent_id and code never change (a moved area is a new row)'
                            USING ERRCODE = 'restrict_violation';
                    END IF;
                    RETURN NEW;
                END IF;

                -- An unknown level, a country, or a missing parent are reported by areas_level_check,
                -- areas_parent_check and areas_parent_id_foreign.
                IF core_area_level_rank(NEW.level) IS NULL OR NEW.level = 'country' OR NEW.parent_id IS NULL THEN
                    RETURN NEW;
                END IF;
                SELECT level INTO parent_level FROM areas WHERE id = NEW.parent_id;
                IF FOUND AND core_area_level_rank(parent_level) <> core_area_level_rank(NEW.level) - 1 THEN
                    RAISE EXCEPTION 'areas: a % must sit under a %, not under a %', NEW.level,
                        (ARRAY['country','division','district','upazila','union'])[core_area_level_rank(NEW.level) - 1],
                        parent_level
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER areas_guard BEFORE INSERT OR UPDATE ON areas
                FOR EACH ROW EXECUTE FUNCTION core_areas_guard();

            CREATE OR REPLACE FUNCTION core_area_level_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                row_json jsonb := to_jsonb(NEW);
                area uuid := (row_json ->> TG_ARGV[0])::uuid;
                wanted text := TG_ARGV[1];
                found_level text;
            BEGIN
                IF area IS NULL THEN
                    RETURN NEW;
                END IF;
                IF wanted LIKE 'column:%' THEN
                    wanted := row_json ->> substr(wanted, 8);
                END IF;
                SELECT level INTO found_level FROM areas WHERE id = area;
                IF FOUND AND found_level IS DISTINCT FROM wanted THEN
                    RAISE EXCEPTION '%.% must name an area of level %; % is a %', TG_TABLE_NAME, TG_ARGV[0],
                        coalesce(wanted, 'none'), area, found_level
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            SQL);

        foreach (self::AREA_COLUMNS as $table => [$column, $level, $extra]) {
            $columns = $extra === null ? $column : "{$column}, {$extra}";
            DB::unprepared(<<<SQL
                ALTER TABLE {$table} ADD CONSTRAINT {$table}_{$column}_foreign
                    FOREIGN KEY ({$column}) REFERENCES areas (id) ON DELETE RESTRICT;
                CREATE TRIGGER {$table}_area_level_guard BEFORE INSERT OR UPDATE OF {$columns} ON {$table}
                    FOR EACH ROW EXECUTE FUNCTION core_area_level_guard('{$column}', '{$level}');
                SQL);
        }
    }

    public function down(): void
    {
        foreach (array_reverse(self::AREA_COLUMNS, true) as $table => [$column]) {
            DB::unprepared(<<<SQL
                DROP TRIGGER IF EXISTS {$table}_area_level_guard ON {$table};
                ALTER TABLE {$table} DROP CONSTRAINT IF EXISTS {$table}_{$column}_foreign;
                SQL);
        }

        Schema::dropIfExists('areas');

        DB::unprepared(<<<'SQL'
            DROP FUNCTION IF EXISTS core_area_level_guard();
            DROP FUNCTION IF EXISTS core_areas_guard();
            DROP FUNCTION IF EXISTS core_area_level_rank(text);
            SQL);
    }
};
