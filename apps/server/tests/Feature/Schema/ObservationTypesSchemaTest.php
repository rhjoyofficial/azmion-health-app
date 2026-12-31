<?php

declare(strict_types=1);

use App\Modules\Vault\Models\CriticalAlert;
use App\Modules\Vault\Models\CriticalValueRule;
use App\Modules\Vault\Models\Observation;
use Database\Seeders\Vault\ObservationTypeSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * Migration 018010 (plan-WP-18, "Database first"): the fixed list of values a person may type, one unit for each, and what the danger
 * check answered. The database refuses a code or a unit outside the list, whoever writes: an alert that silently never fires is the worst
 * this package could do.
 */

function observationTypesMigration(): Migration
{
    return require database_path('migrations/2026_12_30_018010_create_observation_types.php');
}

/** One row of the list, with $over over it. */
function observationTypeRow(array $over = []): array
{
    return [
        'code' => 'zinc', 'unit' => 'mg/L', 'label_bn' => 'নমুনা', 'label_en' => 'Sample', 'value_group' => 'lab', 'plausible_min' => '0.1', 'plausible_max' => '50',
        'age_dependent' => false, 'danger_limits' => 'none', 'sort_order' => 90, 'is_active' => true, ...$over,
    ];
}

describe('observation_types', function (): void {
    it('refuses values outside the rules', function (array $over, string $constraint): void {
        schemaRefuses(fn () => DB::table('observation_types')->insert(observationTypeRow($over)), $constraint);
    })->with([
        'a code with a capital' => [['code' => 'K'], 'observation_types_code_check'],
        'a code with a dash' => [['code' => 'hba-1c'], 'observation_types_code_check'],
        'an empty unit' => [['unit' => ' '], 'observation_types_unit_check'],
        'a group nobody knows' => [['value_group' => 'home'], 'observation_types_value_group_check'],
        'limits upside down' => [['plausible_min' => '5', 'plausible_max' => '4'], 'observation_types_plausible_check'],
        'a danger mark nobody knows' => [['danger_limits' => 'maybe'], 'observation_types_danger_limits_check'],
    ]);

    it('has one active unit for each code, and keeps an old unit beside it', function (): void {
        DB::table('observation_types')->insert(observationTypeRow());

        schemaRefuses(fn () => DB::table('observation_types')->insert(observationTypeRow()), 'observation_types_code_unit_unique');
        schemaRefuses(fn () => DB::table('observation_types')->insert(observationTypeRow(['unit' => 'umol/L'])), 'observation_types_one_active_unique');
        schemaAccepts(fn () => DB::table('observation_types')->insert(observationTypeRow(['unit' => 'umol/L', 'is_active' => false])));
    });

    it('holds the rows of the data file from the migration on, and the seeder keeps it equal to the file', function (): void {
        $file = require database_path('data/observation-types.php');
        $stored = fn (): array => DB::table('observation_types')->where('is_active', true)->orderBy('sort_order')->get()
            ->map(fn (stdClass $row): array => [$row->code, $row->unit, $row->danger_limits, (float) $row->plausible_min])->all();
        $wanted = array_map(fn (array $row): array => [$row['code'], $row['unit'], $row['danger_limits'], (float) $row['plausible_min']], $file);
        expect($stored())->toBe($wanted);

        DB::table('observation_types')->insert(observationTypeRow());
        DB::table('observation_types')->where('code', 'glucose')->update(['is_active' => false, 'label_en' => 'Old words']);
        DB::table('observation_types')->insert([...observationTypeRow(['code' => 'glucose', 'unit' => 'mg/dL'])]);
        $this->seed(ObservationTypeSeeder::class);
        $this->seed(ObservationTypeSeeder::class);

        // A type that left the file stays for the values that name it, and nobody can pick it any more.
        expect($stored())->toBe($wanted)
            ->and(DB::table('observation_types')->where('code', 'zinc')->value('is_active'))->toBeFalse()
            ->and(DB::table('observation_types')->where('code', 'glucose')->where('unit', 'mmol/L')->value('label_en'))->not->toBe('Old words');
    });
});

describe('observations', function (): void {
    it('refuses a number that nobody can check', function (array $over, string $constraint): void {
        schemaRefuses(fn () => Observation::factory()->create($over), $constraint);
    })->with([
        'a code outside the list' => [['code' => 'sugar'], 'observations_code_unit_foreign'],
        'the right code in another unit' => [['code' => 'glucose', 'unit' => 'mg/dL'], 'observations_code_unit_foreign'],
        'a number with no unit' => [['unit' => null], 'observations_unit_check'],
        'a number without the answer of the check' => [['danger_check' => null], 'observations_danger_check_given_check'],
        'an answer nobody knows' => [['danger_check' => 'fine'], 'observations_danger_check_check'],
        'an alert that is not there' => [['folded_into_alert_id' => (string) Str::uuid7()], 'observations_folded_into_alert_id_foreign'],
    ]);

    it('takes every answer, a text with no unit, a deleted value and a value that joined an alert', function (): void {
        schemaAccepts(function (): void {
            foreach (['checked', 'no_limits', 'age_not_covered', 'too_old', 'not_sent'] as $answer) {
                Observation::factory()->create(['danger_check' => $answer]);
            }
            Observation::factory()->create(['value_num' => null, 'value_text' => 'Positive', 'unit' => null, 'danger_check' => null]);
            Observation::factory()->create(['deleted_at' => now()]);
            Observation::factory()->critical()->create(['folded_into_alert_id' => CriticalAlert::factory()]);
        });
    });
});

it('refuses a danger rule outside the list, and keeps a type that a rule or a value names', function (): void {
    schemaRefuses(fn () => CriticalValueRule::factory()->create(['code' => 'glucose', 'unit' => 'mg/dL']), 'critical_value_rules_code_unit_foreign');
    Observation::factory()->create();

    schemaRefuses(fn () => DB::table('observation_types')->where('code', 'potassium')->delete(), 'observations_code_unit_foreign');
});

it('goes down and up again, and stops with a list where a rule names a pair outside the file', function (): void {
    $deleted = Observation::factory()->create(['deleted_at' => now()]);
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    expect(fn () => observationTypesMigration()->down())->toThrow(RuntimeException::class, 'deleted values')
        ->and(Schema::hasTable('observation_types'))->toBeTrue();

    $deleted->delete();
    observationTypesMigration()->down();
    expect(Schema::hasTable('observation_types'))->toBeFalse()
        ->and(Schema::hasColumns('observations', ['danger_check']))->toBeFalse();

    $rule = CriticalValueRule::factory()->create(['code' => 'sugar', 'unit' => 'mg/dL']);
    // As `migrate` runs it: in a transaction, so a refusal leaves nothing behind.
    expect(fn () => DB::transaction(fn () => observationTypesMigration()->up()))->toThrow(RuntimeException::class, 'sugar (mg/dL)')
        ->and(Schema::hasTable('observation_types'))->toBeFalse();

    $rule->delete();
    observationTypesMigration()->up();
    expect(DB::table('observation_types')->count())->toBe(count(require database_path('data/observation-types.php')))
        ->and(Schema::hasColumns('observations', ['danger_check', 'deleted_at', 'folded_into_alert_id']))->toBeTrue();
});
