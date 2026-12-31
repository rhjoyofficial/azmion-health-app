<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

use Carbon\CarbonImmutable;

/** What one basket costs less, worked out by the module of the perks (plan-WP-14 decision 1). Nothing is put aside by it. */
final readonly class Discount
{
    /**
     * @param  int  $perkTaka  of the step in the Bionic shop
     * @param  int  $loyaltyTaka  of the loyalty step
     * @param  string|null  $couponCode  the code as we write it, so that a page shows which one counts
     * @param  int  $tokensPerTaka  the number of tokens for one taka now; the basket keeps it
     * @param  int  $mostTokenTaka  as much of this basket could be paid with tokens now
     * @param  int  $freeTokens  all tokens of the payer that may be used now
     * @param  CarbonImmutable|null  $firstEnd  the last moment of those that end first, and how many they are
     */
    public function __construct(
        public int $perkTaka = 0,
        public ?string $perkTierId = null,
        public int $loyaltyTaka = 0,
        public ?string $loyaltyTierId = null,
        public int $couponTaka = 0,
        public ?string $couponId = null,
        public ?string $couponCode = null,
        public int $tokenTaka = 0,
        public int $tokensPerTaka = 0,
        public int $mostTokenTaka = 0,
        public int $freeTokens = 0,
        public ?CarbonImmutable $firstEnd = null,
        public int $firstEndTokens = 0,
    ) {}

    public function parts(): DiscountParts
    {
        return new DiscountParts($this->perkTaka + $this->loyaltyTaka, $this->couponTaka, $this->tokenTaka);
    }

    public function total(): int
    {
        return $this->parts()->total();
    }

    public function tokens(): int
    {
        return $this->tokenTaka * $this->tokensPerTaka;
    }

    /** $taka less, because the bank takes no sum as small as what was left: tokens give way first, then the coupon, then the steps. */
    public function without(int $taka): self
    {
        $gives = $this->parts()->first($taka);
        $loyalty = min($gives->tierTaka, $this->loyaltyTaka);
        $perk = $gives->tierTaka - $loyalty;

        return new self($this->perkTaka - $perk, $this->perkTierId, $this->loyaltyTaka - $loyalty, $this->loyaltyTierId,
            $this->couponTaka - $gives->couponTaka, $this->couponId, $this->couponCode, $this->tokenTaka - $gives->tokenTaka, $this->tokensPerTaka, $this->mostTokenTaka,
            $this->freeTokens, $this->firstEnd, $this->firstEndTokens);
    }

    /**
     * The columns of `checkouts`. A step, a coupon or a token value that gives nothing leaves no trace.
     *
     * @return array<string, int|string|null>
     */
    public function columns(): array
    {
        return [
            'perk_discount_taka' => $this->perkTaka,
            'perk_tier_id' => $this->perkTaka === 0 ? null : $this->perkTierId,
            'loyalty_discount_taka' => $this->loyaltyTaka,
            'loyalty_tier_id' => $this->loyaltyTaka === 0 ? null : $this->loyaltyTierId,
            'coupon_discount_taka' => $this->couponTaka,
            'token_discount_taka' => $this->tokenTaka,
            'tokens_per_taka_snapshot' => $this->tokenTaka === 0 ? null : $this->tokensPerTaka,
            'tokens_spent' => $this->tokens(),
        ];
    }
}
