<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

use App\Modules\Payments\Models\Checkout;

/** What a written basket says about its discounts, for the module that gives them. Read now, never kept. */
final readonly class BasketSums
{
    private function __construct(
        public string $id,
        public string $payerId,
        public int $listTaka,
        public int $tierTaka,
        public int $couponTaka,
        public int $tokenTaka,
        public int $tokensSpent,
        public int $tokensPerTaka,
    ) {}

    public static function of(string $basketId): self
    {
        $row = Checkout::query()->findOrFail($basketId);

        return new self($row->id, $row->payer_user_id, $row->subtotal_taka, $row->perk_discount_taka + $row->loyalty_discount_taka, $row->coupon_discount_taka,
            $row->token_discount_taka, $row->tokens_spent, (int) $row->tokens_per_taka_snapshot);
    }

    /** Has this login ever begun to pay for something? */
    public static function hasAny(string $payerId): bool
    {
        return Checkout::query()->where('payer_user_id', $payerId)->exists();
    }

    /**
     * @param  list<string>  $basketIds
     * @return list<string> who pays with tokens in one of these baskets
     */
    public static function payersWithTokens(array $basketIds): array
    {
        return array_values(Checkout::query()->whereKey($basketIds)->where('tokens_spent', '>', 0)->distinct()->pluck('payer_user_id')->all());
    }
}
