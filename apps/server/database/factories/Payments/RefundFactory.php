<?php

declare(strict_types=1);

namespace Database\Factories\Payments;

use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: a requested 100 taka cash refund (reason 'admin', so no cause_ref) of a fresh paid 500 taka checkout, back
 * to the original method from the checkout's paid gateway payment. Pass a checkout_id to refund an existing checkout
 * (a paid payment of that checkout's total is made for it), or payment_id => null for a wallet-only refund.
 *
 * @extends Factory<Refund>
 */
final class RefundFactory extends Factory
{
    protected $model = Refund::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'checkout_id' => Checkout::factory()->paid(),
            'payment_id' => fn (array $attributes) => Payment::factory()->paid()->create([
                'checkout_id' => $attributes['checkout_id'],
                'amount_taka' => Checkout::query()->whereKey($attributes['checkout_id'])->value('total_taka'),
            ])->id,
            'amount_taka' => 100,
            'cash_taka' => 100,
            'wallet_taka' => 0,
            'fraction_bp' => 2000,
            'coupon_released_taka' => 0,
            'token_released_taka' => 0,
            'doctor_clawback_taka' => 0,
            'platform_part_taka' => 0,
            'clawback_account' => null,
            'destination' => 'original_method',
            'reason_code' => 'admin',
            'cause_ref' => null,
            'rule_snapshot' => ['rule' => 'admin'],
            'status' => 'requested',
            'requested_by' => null,
            'approved_by' => null,
        ];
    }
}
