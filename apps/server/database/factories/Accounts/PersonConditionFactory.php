<?php

declare(strict_types=1);

namespace Database\Factories\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PersonCondition;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PersonCondition>
 */
final class PersonConditionFactory extends Factory
{
    protected $model = PersonCondition::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'person_id' => Person::factory(),
            'code' => '5A11',
            'text_enc' => 'Type 2 diabetes',
            'status' => 'active',
            'recorded_by' => User::factory(),
        ];
    }
}
