<?php

declare(strict_types=1);

namespace Database\Factories\Vault;

use App\Core\RuleSets\RuleSetKind;
use App\Modules\Vault\Models\CriticalValueRule;
use Illuminate\Database\Eloquent\Factories\Factory;
use Tests\Support\RuleSetFixtures;

/**
 * Default: the potassium limits (below 2.5 or above 6.5 mmol/L) inside a fresh draft rule set of kind
 * 'critical_values'. The rule set row is written straight to `rule_sets` as a sample-mode draft: the Core
 * RuleSetService owns real versions, and a schema test needs only the row. Entries can be written only while
 * their rule set is a draft (plan-WP-04 decision 6).
 *
 * @extends Factory<CriticalValueRule>
 */
final class CriticalValueRuleFactory extends Factory
{
    protected $model = CriticalValueRule::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'rule_set_id' => fn (): string => self::sampleRuleSetId(),
            'code' => 'potassium',
            'unit' => 'mmol/L',
            'low_critical' => '2.5000',
            'high_critical' => '6.5000',
            'message_bn' => 'পটাশিয়াম বিপজ্জনক মাত্রায়। এখনই ডাক্তারের সাথে কথা বলুন।',
            'message_en' => 'Potassium is at a dangerous level. Talk to a doctor now.',
        ];
    }

    /** A draft rule set of $kind (sample mode), the next free version number of that kind (the one test helper). */
    public static function sampleRuleSetId(string $kind = 'critical_values'): string
    {
        return RuleSetFixtures::draft(RuleSetKind::from($kind));
    }
}
