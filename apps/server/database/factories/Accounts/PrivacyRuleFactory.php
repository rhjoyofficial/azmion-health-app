<?php

declare(strict_types=1);

namespace Database\Factories\Accounts;

use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PrivacyRule;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Default: one vault item hidden from every other family adult.
 *
 * @extends Factory<PrivacyRule>
 */
final class PrivacyRuleFactory extends Factory
{
    protected $model = PrivacyRule::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'person_id' => Person::factory(),
            'item_type' => 'vault_items',
            'item_id' => (string) Str::uuid7(),
            'hidden_from_user_id' => null,
        ];
    }
}
