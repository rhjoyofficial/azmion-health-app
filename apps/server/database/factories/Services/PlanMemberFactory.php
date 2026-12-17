<?php

declare(strict_types=1);

namespace Database\Factories\Services;

use App\Modules\Accounts\Models\Person;
use App\Modules\Services\Models\PlanMember;
use App\Modules\Services\Models\PlanSubscription;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: a fresh person added now to a fresh active subscription.
 *
 * @extends Factory<PlanMember>
 */
final class PlanMemberFactory extends Factory
{
    protected $model = PlanMember::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'subscription_id' => PlanSubscription::factory(),
            'person_id' => Person::factory(),
            'added_at' => CarbonImmutable::now(),
            'removed_at' => null,
        ];
    }
}
