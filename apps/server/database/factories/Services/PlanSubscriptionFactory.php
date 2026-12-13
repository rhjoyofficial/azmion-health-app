<?php

declare(strict_types=1);

namespace Database\Factories\Services;

use App\Models\User;
use App\Modules\Services\Models\CorporateAccount;
use App\Modules\Services\Models\Plan;
use App\Modules\Services\Models\PlanSubscription;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Default: an active subscription of a fresh plan held by a fresh patient login, running from yesterday for a year
 * (Asia/Dhaka calendar), with the plan's benefits as its snapshot and no checkout. Members are separate rows.
 * corporate() makes the holder a company instead.
 *
 * @extends Factory<PlanSubscription>
 */
final class PlanSubscriptionFactory extends Factory
{
    protected $model = PlanSubscription::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'id' => fn (): string => (string) Str::uuid7(),
            'plan_id' => Plan::factory(),
            'holder_user_id' => User::factory(),
            'corporate_account_id' => null,
            'checkout_id' => null,
            'benefits_snapshot' => fn (array $attributes) => Plan::query()->whereKey($attributes['plan_id'])->firstOrFail()->getAttribute('benefits'),
            'starts_on' => CarbonImmutable::now('Asia/Dhaka')->subDay()->toDateString(),
            'ends_on' => CarbonImmutable::now('Asia/Dhaka')->addDays(364)->toDateString(),
            'status' => 'active',
        ];
    }

    public function corporate(): static
    {
        return $this->state(fn (array $attributes) => [
            'holder_user_id' => null,
            'corporate_account_id' => CorporateAccount::factory(),
        ]);
    }
}
