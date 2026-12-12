<?php

declare(strict_types=1);

namespace Database\Factories\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PersonAllergy;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PersonAllergy>
 */
final class PersonAllergyFactory extends Factory
{
    protected $model = PersonAllergy::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'person_id' => Person::factory(),
            'substance' => 'Penicillin',
            'substance_generic' => 'penicillin',
            'reaction_enc' => 'Skin rash',
            'severity' => 'moderate',
            'recorded_by' => User::factory(),
            'source' => 'patient',
        ];
    }
}
