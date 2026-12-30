<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The fixed list of values a person may type, and what the danger check answered (plan-WP-18, "Database first", 018010).
 *
 * - `observation_types`: one active unit for each code. The danger rules match on exactly (code, unit): with free text a value typed as
 *   "sugar" would never meet the rule "glucose", and the alert would silently never come. So the values and the rules point at this list.
 * - `observations.danger_check`: a number is saved checked, or with the reason why it was not. `deleted_at` hides a value until the
 *   clean-up removes it. `folded_into_alert_id` names the waiting alert that this value joined.
 *
 * The rows come from `database/data/observation-types.php`, before the foreign keys; ObservationTypeSeeder keeps them equal to it later.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(self::TYPES);
        $this->fill();
        $this->refuseWhatIsNotListed();
        DB::unprepared(self::VALUES);
    }

    public function down(): void
    {
        if (DB::table('observations')->whereNotNull('deleted_at')->exists()) {
            throw new RuntimeException('observations still holds deleted values, and without this column they would come back to life. Run the clean-up of the vault first.');
        }
        DB::unprepared(self::DOWN);
    }

    private function fill(): void
    {
        foreach (require database_path('data/observation-types.php') as $index => $type) {
            unset($type['other_unit']);
            DB::table('observation_types')->insert([...$type, 'sort_order' => $index + 1, 'is_active' => true]);
        }
    }

    /** The keys below would say no with one row and no list. */
    private function refuseWhatIsNotListed(): void
    {
        /** @var list<object{code: string, unit: string}> $unknown */
        $unknown = DB::select(<<<'SQL'
            SELECT DISTINCT code, unit FROM (SELECT code, unit FROM critical_value_rules UNION ALL SELECT code, unit FROM observations WHERE unit IS NOT NULL) named
             WHERE NOT EXISTS (SELECT 1 FROM observation_types t WHERE t.code = named.code AND t.unit = named.unit) ORDER BY code, unit
            SQL);
        if ($unknown !== []) {
            throw new RuntimeException('These values are not in database/data/observation-types.php, but a rule or a stored value names them: '
                .implode(', ', array_map(fn (object $row): string => "{$row->code} ({$row->unit})", $unknown)));
        }
    }

    private const string TYPES = <<<'SQL'
        CREATE TABLE observation_types (
            id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
            code text NOT NULL,
            unit text NOT NULL,
            label_bn text NOT NULL,
            label_en text NOT NULL,
            value_group text NOT NULL,
            plausible_min numeric(14,4) NULL,
            plausible_max numeric(14,4) NULL,
            age_dependent boolean NOT NULL,
            danger_limits text NOT NULL,
            sort_order integer NOT NULL,
            is_active boolean NOT NULL,
            created_at timestamptz(6) NOT NULL DEFAULT now(),
            updated_at timestamptz(6) NOT NULL DEFAULT now(),
            CONSTRAINT observation_types_code_unit_unique UNIQUE (code, unit),
            CONSTRAINT observation_types_code_check CHECK (code ~ '^[a-z][a-z0-9_]*$'),
            CONSTRAINT observation_types_unit_check CHECK (btrim(unit) <> ''),
            CONSTRAINT observation_types_value_group_check CHECK (value_group IN ('lab','wellness','both')),
            CONSTRAINT observation_types_plausible_check CHECK (plausible_min < plausible_max),
            CONSTRAINT observation_types_danger_limits_check CHECK (danger_limits IN ('required','none'))
        );
        CREATE UNIQUE INDEX observation_types_one_active_unique ON observation_types (code) WHERE is_active;
        SQL;

    private const string VALUES = <<<'SQL'
        ALTER TABLE observations
            ADD COLUMN deleted_at timestamptz(6) NULL,
            ADD COLUMN danger_check text NULL,
            ADD COLUMN folded_into_alert_id uuid NULL,
            ADD CONSTRAINT observations_code_unit_foreign FOREIGN KEY (code, unit) REFERENCES observation_types (code, unit) ON DELETE RESTRICT,
            ADD CONSTRAINT observations_folded_into_alert_id_foreign FOREIGN KEY (folded_into_alert_id) REFERENCES critical_alerts (id) ON DELETE RESTRICT,
            -- The key above is not asked while the unit is NULL. A test without a unit has the unit `1` in the list.
            ADD CONSTRAINT observations_unit_check CHECK (value_num IS NULL OR unit IS NOT NULL),
            ADD CONSTRAINT observations_danger_check_check CHECK (danger_check IN ('checked','no_limits','age_not_covered','too_old','not_sent')),
            ADD CONSTRAINT observations_danger_check_given_check CHECK (value_num IS NULL OR danger_check IS NOT NULL);
        -- The foreign keys of the list.
        CREATE INDEX observations_type_index ON observations (code, unit);
        CREATE INDEX observations_folded_into_alert_id_index ON observations (folded_into_alert_id);
        -- Q: deleted values that still exist (clean-up).
        CREATE INDEX observations_purge_index ON observations (deleted_at) WHERE deleted_at IS NOT NULL;

        ALTER TABLE critical_value_rules
            ADD CONSTRAINT critical_value_rules_code_unit_foreign FOREIGN KEY (code, unit) REFERENCES observation_types (code, unit) ON DELETE RESTRICT;
        CREATE INDEX critical_value_rules_type_index ON critical_value_rules (code, unit);
        SQL;

    private const string DOWN = <<<'SQL'
        ALTER TABLE critical_value_rules DROP CONSTRAINT critical_value_rules_code_unit_foreign;
        DROP INDEX critical_value_rules_type_index;
        ALTER TABLE observations
            DROP CONSTRAINT observations_code_unit_foreign,
            DROP CONSTRAINT observations_folded_into_alert_id_foreign,
            DROP CONSTRAINT observations_unit_check,
            DROP CONSTRAINT observations_danger_check_check,
            DROP CONSTRAINT observations_danger_check_given_check;
        DROP INDEX observations_type_index, observations_folded_into_alert_id_index, observations_purge_index;
        ALTER TABLE observations DROP COLUMN deleted_at, DROP COLUMN danger_check, DROP COLUMN folded_into_alert_id;
        DROP TABLE observation_types;
        SQL;
};
