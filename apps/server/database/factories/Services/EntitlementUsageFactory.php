<?php

declare(strict_types=1);

namespace Database\Factories\Services;

use App\Modules\Accounts\Models\Person;
use App\Modules\Services\Models\EntitlementUsage;
use App\Modules\Services\Models\PackagePurchase;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: one live GP consult used now from a fresh active package purchase of the same fresh person (for no
 * particular booking or order). Pass source_id (and source_type 'plan') to use an existing source.
 *
 * @extends Factory<EntitlementUsage>
 */
final class EntitlementUsageFactory extends Factory
{
    protected $model = EntitlementUsage::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'person_id' => Person::factory(),
            'source_type' => 'package',
            'source_id' => fn (array $attributes) => PackagePurchase::factory()->create(['person_id' => $attributes['person_id']])->id,
            'benefit_key' => 'gp_consult_count',
            'booking_id' => null,
            'service_order_id' => null,
            'used_at' => CarbonImmutable::now(),
            'reversed_at' => null,
        ];
    }
}
