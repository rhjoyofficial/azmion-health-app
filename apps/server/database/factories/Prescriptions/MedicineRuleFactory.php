<?php

declare(strict_types=1);

namespace Database\Factories\Prescriptions;

use App\Core\Ids\SystemActor;
use App\Modules\Prescriptions\Models\MedicineRule;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/**
 * Default: an 'allow' row for one generic on list O, in a new draft medicine_rules rule set. The rule set row is
 * written straight to `rule_sets` (sample mode): the Core RuleSetService owns real versions.
 *
 * @extends Factory<MedicineRule>
 */
final class MedicineRuleFactory extends Factory
{
    protected $model = MedicineRule::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'rule_set_id' => fn (): string => self::draftRuleSetId(),
            'match_type' => 'generic',
            'generic_name' => fake()->unique()->lexify('generic-??????'),
            'medicine_id' => null,
            'list_tag' => 'O',
            // An object, not a list: json_encode([]) would store a JSON array.
            'applies_when' => new stdClass,
            'on_violation' => 'allow',
        ];
    }

    /** A draft rule set of $kind (sample mode), the next free version number. */
    public static function draftRuleSetId(string $kind = 'medicine_rules'): string
    {
        $id = (string) Str::uuid7();
        $version = (int) DB::table('rule_sets')->where('kind', $kind)->max('version_no') + 1;
        DB::table('rule_sets')->insert([
            'id' => $id,
            'kind' => $kind,
            'version_no' => $version,
            'status' => 'draft',
            'title' => 'Sample '.$kind.' v'.$version,
            'change_note' => 'Sample data',
            'created_by' => SystemActor::ID,
            'sample_mode' => true,
        ]);

        return $id;
    }
}
