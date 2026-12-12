<?php

declare(strict_types=1);

namespace Database\Factories\Accounts;

use App\Core\Crypto\BlindIndex;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PersonIdentity;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PersonIdentity>
 */
final class PersonIdentityFactory extends Factory
{
    protected $model = PersonIdentity::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        $nid = fake()->numerify('##########');

        return [
            'person_id' => Person::factory(),
            'nid_number_enc' => $nid,
            'nid_hash' => BlindIndex::of(BlindIndex::NID, $nid),
            'address_enc' => 'House 12, Road 3, Barguna',
        ];
    }

    /** A given NID with its matching blind index. */
    public function nid(string $nid): static
    {
        return $this->state(fn (array $attributes) => [
            'nid_number_enc' => $nid,
            'nid_hash' => BlindIndex::of(BlindIndex::NID, $nid),
        ]);
    }
}
