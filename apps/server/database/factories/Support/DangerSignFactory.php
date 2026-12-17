<?php

declare(strict_types=1);

namespace Database\Factories\Support;

use App\Modules\Support\Models\DangerSign;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: a breathing danger sign for everyone, sending the person to the emergency screen first, in a fresh draft
 * `danger_signs` rule set (entries can be written only while the set is a draft).
 *
 * @extends Factory<DangerSign>
 */
final class DangerSignFactory extends Factory
{
    protected $model = DangerSign::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'rule_set_id' => fn (): string => SupportRuleSets::draft('danger_signs'),
            'code' => 'breathing_'.fake()->unique()->numerify('####'),
            'label_bn' => 'শ্বাস নিতে কষ্ট',
            'label_en' => 'Hard to breathe',
            'applies_to' => 'all',
            'ai_trigger_phrases_bn' => ['শ্বাস নিতে পারছি না'],
            'ai_trigger_phrases_en' => ['cannot breathe', 'short of breath'],
            'action' => 'emergency_first',
            'sort' => 1,
        ];
    }
}
