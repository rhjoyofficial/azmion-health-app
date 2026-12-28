<?php

declare(strict_types=1);

namespace Database\Factories\Payments;

use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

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
            // plan-WP-13, 013010. Money for the wallet that names a payment came from that payment, all of it.
            'from_payment_taka' => fn (array $attributes): int => $attributes['destination'] === 'wallet' && $attributes['payment_id'] !== null
                ? $attributes['amount_taka'] : $attributes['cash_taka'],
            'base_taka' => fn (array $attributes): int => $attributes['amount_taka'],
            'to_send_taka' => 0,
            'second_person_needed' => false,
            'gateway_refund_no' => fn (): string => 'R'.Str::random(25),
        ];
    }

    /**
     * A refund in a later status, reached the legal way (WP-04 verifier round 1: the database creates refunds only as
     * `requested`): insert as requested, then walk the status machine. A `completed_at` passed to create() is written
     * on the last step. A plain create(['status' => ...]) stays a raw insert, which the database refuses.
     */
    public function walkedTo(string $status): static
    {
        $steps = self::PATHS[$status];
        /** @var \WeakMap<Refund, mixed> $completedAt */
        $completedAt = new \WeakMap;

        return $this->state(['status' => 'requested'])
            ->afterMaking(function (Refund $refund) use ($completedAt): void {
                $completedAt[$refund] = $refund->getAttribute('completed_at');
                $refund->setAttribute('status', 'requested');
                $refund->setAttribute('completed_at', null);
            })
            ->afterCreating(function (Refund $refund) use ($steps, $completedAt): void {
                foreach ($steps as $index => $step) {
                    $last = $index === array_key_last($steps);
                    Refund::query()->whereKey($refund->getKey())->update(
                        $last ? ['status' => $step, 'completed_at' => $completedAt[$refund] ?? null] : ['status' => $step]);
                }
                $refund->refresh();
            });
    }

    /** @var array<string, list<string>> the legal walk from `requested` to each later status */
    private const PATHS = [
        'requested' => [],
        'approved' => ['approved'],
        'initiated' => ['approved', 'initiated'],
        'succeeded' => ['approved', 'initiated', 'succeeded'],
        'failed' => ['approved', 'initiated', 'failed'],
        'rejected' => ['rejected'],
    ];
}
