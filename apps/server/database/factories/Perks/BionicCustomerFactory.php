<?php

declare(strict_types=1);

namespace Database\Factories\Perks;

use App\Core\Crypto\BlindIndex;
use App\Modules\Perks\Models\BionicCustomer;
use App\Modules\Perks\Models\CustomerType;
use App\Modules\Perks\Models\PerkTier;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Default: a sample shop customer with a fresh tier and type, the phone kept as its blind index.
 *
 * @extends Factory<BionicCustomer>
 */
final class BionicCustomerFactory extends Factory
{
    protected $model = BionicCustomer::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'shop_customer_ref' => fn (): string => 'SAMPLE-SHOP-'.Str::uuid7(),
            'phone_hash' => fn (): string => BlindIndex::of(BlindIndex::PHONE, '+8801'.fake()->unique()->numerify('#########')),
            'perk_tier_key' => fn (): string => (string) PerkTier::factory()->create()->getAttribute('key'),
            'customer_type_key' => fn (): string => (string) CustomerType::factory()->create()->getAttribute('key'),
            'is_sample' => true,
            'imported_at' => CarbonImmutable::now(),
        ];
    }
}
