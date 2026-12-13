<?php

declare(strict_types=1);

namespace Database\Factories\Payments;

use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Payments\Models\Checkout;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Default: an open 500 taka booking checkout of a fresh patient, paid for by the patient's own login, no discounts.
 * purpose_id is polymorphic (no FK): a fresh uuid. paid() settles it as the database expects
 * (money paid = total + wallet used); the gateway payment itself is a separate Payment row.
 *
 * @extends Factory<Checkout>
 */
final class CheckoutFactory extends Factory
{
    protected $model = Checkout::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'person_id' => Person::factory(),
            'payer_user_id' => fn (array $attributes) => Person::query()->whereKey($attributes['person_id'])->value('user_id')
                ?? User::factory(),
            'purpose_type' => 'booking',
            'purpose_id' => fn (): string => (string) Str::uuid7(),
            'subtotal_taka' => 500,
            'total_taka' => 500,
            'money_model' => 'platform_collects',
            'discount_borne_by' => 'platform',
            'money_paid_taka' => 0,
            'refunded_taka' => 0,
            'status' => 'open',
            'expires_at' => CarbonImmutable::now()->addMinutes(15),
        ];
    }

    /** Settled: money paid = total + wallet used (plan-WP-04 R6). */
    public function paid(): static
    {
        return $this->state([
            'status' => 'paid',
            // A closure, so it sees the final total and wallet (overrides passed to create() included).
            'money_paid_taka' => fn (array $attributes): int => (int) $attributes['total_taka'] + (int) ($attributes['wallet_used_taka'] ?? 0),
        ]);
    }
}
