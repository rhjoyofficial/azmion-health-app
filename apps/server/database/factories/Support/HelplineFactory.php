<?php

declare(strict_types=1);

namespace Database\Factories\Support;

use App\Modules\Support\Models\Helpline;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: the national emergency number in a fresh draft `helplines` rule set (entries can be written only while
 * the set is a draft).
 *
 * @extends Factory<Helpline>
 */
final class HelplineFactory extends Factory
{
    protected $model = Helpline::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'rule_set_id' => fn (): string => SupportRuleSets::draft('helplines'),
            'name_en' => 'National emergency service',
            'name_bn' => 'জাতীয় জরুরি সেবা',
            'number' => '999',
            'scope' => 'national',
            'area_id' => null,
            'available' => '24/7',
            'sort' => 1,
        ];
    }
}
