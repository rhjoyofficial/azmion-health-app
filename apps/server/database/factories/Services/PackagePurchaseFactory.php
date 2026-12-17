<?php

declare(strict_types=1);

namespace Database\Factories\Services;

use App\Modules\Accounts\Models\Person;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Services\Models\Package;
use App\Modules\Services\Models\PackagePurchase;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Default: an active purchase of a fresh package by a fresh patient, running from yesterday for 90 days (Asia/Dhaka
 * calendar), with the package's benefits as its snapshot. Its id is made up front so its checkout (purpose package,
 * same person) can name it, as the composite FKs require (plan-WP-05 decision 5).
 *
 * @extends Factory<PackagePurchase>
 */
final class PackagePurchaseFactory extends Factory
{
    protected $model = PackagePurchase::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'id' => fn (): string => (string) Str::uuid7(),
            'person_id' => Person::factory(),
            'package_id' => Package::factory(),
            'checkout_id' => fn (array $attributes) => Checkout::factory()->create([
                'person_id' => $attributes['person_id'],
                'purpose_type' => 'package',
                'purpose_id' => $attributes['id'],
            ])->id,
            'benefits_snapshot' => fn (array $attributes) => Package::query()->whereKey($attributes['package_id'])->firstOrFail()->getAttribute('benefits'),
            'starts_on' => CarbonImmutable::now('Asia/Dhaka')->subDay()->toDateString(),
            'ends_on' => CarbonImmutable::now('Asia/Dhaka')->addDays(89)->toDateString(),
            'status' => 'active',
        ];
    }
}
