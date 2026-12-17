<?php

declare(strict_types=1);

namespace Database\Factories\Payments;

use App\Modules\Payments\Models\PayoutItem;
use App\Modules\Payments\Models\PayoutRun;
use App\Modules\Payments\Models\WithdrawalRequest;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: a pending bank payout of a fresh approved withdrawal request, in a draft run. The doctor and amount follow
 * the request (composite FK). After creating, it does what the payout Action does in the same transaction: adds the
 * amount to the run total and moves the request to 'in_payout' naming this item, so the commit checks hold.
 *
 * @extends Factory<PayoutItem>
 */
final class PayoutItemFactory extends Factory
{
    protected $model = PayoutItem::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'payout_run_id' => PayoutRun::factory(),
            'withdrawal_request_id' => WithdrawalRequest::factory()->approved(),
            'doctor_id' => fn (array $attributes) => WithdrawalRequest::query()->whereKey($attributes['withdrawal_request_id'])->value('doctor_id'),
            'amount_taka' => fn (array $attributes) => WithdrawalRequest::query()->whereKey($attributes['withdrawal_request_id'])->value('amount_taka'),
            'method' => 'bank',
            'reference' => null,
            'status' => 'pending',
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(function (PayoutItem $item): void {
            // getAttribute: the columns come from raw SQL, which Larastan cannot read.
            PayoutRun::query()->whereKey($item->getAttribute('payout_run_id'))
                ->increment('total_taka', (int) $item->getAttribute('amount_taka'));
            WithdrawalRequest::query()->whereKey($item->getAttribute('withdrawal_request_id'))
                ->update(['status' => 'in_payout', 'payout_item_id' => $item->getKey()]);
        });
    }
}
