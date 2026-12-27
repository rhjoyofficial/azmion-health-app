<?php

declare(strict_types=1);

namespace Database\Factories\Payments;

use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\Payment;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: a 500 taka SSLCommerz payment just started for a fresh checkout. paid() marks it validated and paid.
 *
 * @extends Factory<Payment>
 */
final class PaymentFactory extends Factory
{
    protected $model = Payment::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'checkout_id' => Checkout::factory(),
            'amount_taka' => 500,
            'currency' => 'BDT',
            'gateway' => 'sslcommerz',
            'method' => null,
            'late_after_hold' => false,
            'tran_id' => 'TRN-'.fake()->unique()->bothify('##########??'),
            'status' => 'initiated',
            // Paid money that bought nothing says why (plan-WP-13, 013005).
            'unused_reason' => fn (array $attributes): ?string => $attributes['late_after_hold']
                && in_array($attributes['status'], ['paid', 'partially_refunded', 'refunded'], true) ? 'too_late' : null,
        ];
    }

    public function paid(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'paid',
            'method' => 'bkash',
            'paid_at' => CarbonImmutable::now(),
            'validated_at' => CarbonImmutable::now(),
        ]);
    }
}
