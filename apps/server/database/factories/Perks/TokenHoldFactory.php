<?php

declare(strict_types=1);

namespace Database\Factories\Perks;

use App\Modules\Payments\Models\Checkout;
use App\Modules\Perks\Models\TokenHold;
use App\Modules\Perks\Models\TokenLot;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: 2,400 tokens (20 taka) of a fresh lot, put aside for a fresh basket of its owner that is at the bank with 480 taka to pay.
 *
 * @extends Factory<TokenHold>
 */
final class TokenHoldFactory extends Factory
{
    protected $model = TokenHold::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'tokens' => 2400,
            'lot_id' => fn (array $attributes): string => (string) TokenLot::factory()->create(['amount' => $attributes['tokens']])->getKey(),
            'checkout_id' => fn (array $attributes): string => (string) Checkout::factory()->create([
                'payer_user_id' => TokenLot::query()->whereKey($attributes['lot_id'])->value('user_id'),
                'token_discount_taka' => intdiv((int) $attributes['tokens'], 120), 'tokens_per_taka_snapshot' => 120, 'tokens_spent' => $attributes['tokens'],
                'total_taka' => 500 - intdiv((int) $attributes['tokens'], 120), 'status' => 'awaiting_payment',
            ])->getKey(),
        ];
    }
}
