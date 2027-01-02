<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Modules\Payments\Contracts\Discount;
use App\Modules\Payments\Contracts\SaleFacts;

/** The price lines of one basket (plan-WP-13 decision 4). Always worked out by the server, never taken from a browser. */
final readonly class Quote
{
    /**
     * @param  int  $chargeTaka  our service charge on top of the fee; only with `pass_through` (decision 18)
     * @param  list<DueLine>  $dues
     * @param  int  $walletTaka  what the wallet pays of it
     * @param  bool  $isDifference  the fee is the difference to a dearer doctor; 0: only a due is paid
     * @param  SaleFacts|null  $sale  the fee is the price of an order at this partner
     */
    public function __construct(
        public string $moneyModel,
        public int $feeTaka,
        public int $chargeTaka,
        public array $dues,
        public int $walletTaka,
        public bool $isDifference = false,
        public Discount $discount = new Discount,
        public ?SaleFacts $sale = null,
    ) {}

    /** The list price of what is bought: without dues, and before our discounts. */
    public function priceTaka(): int
    {
        return $this->feeTaka + $this->chargeTaka;
    }

    public function duesTaka(): int
    {
        return array_sum(array_column($this->dues, 'taka'));
    }

    /** What the bank is asked for. */
    public function toPayTaka(): int
    {
        return $this->priceTaka() - $this->discount->total() + $this->duesTaka() - $this->walletTaka;
    }

    /**
     * The rows of `checkout_lines`. The descriptions are words for finance; a page and a paper take theirs from the kind.
     *
     * @return list<array<string, string|int|null>>
     */
    public function lines(?string $doctorId): array
    {
        $lines = match (true) {
            $this->isDueAlone() => [],
            // Finance reads these lines: they do not say which test or which medicine it was.
            $this->sale !== null => [['kind' => $this->feeKind(), 'description' => 'partner order', 'amount_taka' => $this->feeTaka,
                'vat_class' => 'none', 'payee_type' => 'partner', 'payee_id' => $this->sale->partnerId]],
            default => [['kind' => $this->feeKind(), 'description' => $this->isDifference ? 'fee difference' : 'consult', 'amount_taka' => $this->feeTaka,
                'vat_class' => 'exempt', 'payee_type' => $doctorId === null ? 'platform' : 'doctor', 'payee_id' => $doctorId]],
        };
        if ($this->chargeTaka > 0) {
            $lines[] = ['kind' => 'platform_fee', 'description' => 'service charge', 'amount_taka' => $this->chargeTaka, 'vat_class' => 'taxable', 'payee_type' => 'platform'];
        }
        foreach ($this->discountLines() as $kind => $taka) {
            $lines[] = ['kind' => $kind, 'description' => str_replace('_', ' ', $kind), 'amount_taka' => -$taka, 'vat_class' => 'none'];
        }
        foreach ($this->dues as $due) {
            $lines[] = ['kind' => 'due', 'description' => 'fee difference of before', 'amount_taka' => $due->taka, 'vat_class' => 'none', 'patient_due_id' => $due->dueId];
        }
        if ($this->walletTaka > 0) {
            $lines[] = ['kind' => 'wallet', 'description' => 'paid from the wallet', 'amount_taka' => -$this->walletTaka, 'vat_class' => 'none'];
        }

        return $lines;
    }

    /** @return array{lines: list<array{kind: string, taka: int}>, to_pay_taka: int} */
    public function toArray(): array
    {
        $lines = $this->isDueAlone() ? [] : [['kind' => $this->feeKind(), 'taka' => $this->feeTaka]];
        if ($this->chargeTaka > 0) {
            $lines[] = ['kind' => 'platform_fee', 'taka' => $this->chargeTaka];
        }
        foreach ($this->discountLines() as $kind => $taka) {
            $lines[] = ['kind' => $kind, 'taka' => -$taka];
        }
        foreach ($this->dues as $due) {
            $lines[] = ['kind' => 'due', 'taka' => $due->taka];
        }
        if ($this->walletTaka > 0) {
            $lines[] = ['kind' => 'wallet', 'taka' => -$this->walletTaka];
        }

        return ['lines' => $lines, 'to_pay_taka' => $this->toPayTaka()];
    }

    /** @return array<string, int> kind of `checkout_lines` => taka, in the order in which they are taken off */
    private function discountLines(): array
    {
        return array_filter(['perk_discount' => $this->discount->perkTaka, 'loyalty_discount' => $this->discount->loyaltyTaka,
            'coupon_discount' => $this->discount->couponTaka, 'token_discount' => $this->discount->tokenTaka]);
    }

    private function feeKind(): string
    {
        return match (true) {
            $this->sale !== null => 'service_item',
            $this->isDifference => 'fee_difference',
            default => 'doctor_service',
        };
    }

    private function isDueAlone(): bool
    {
        return $this->isDifference && $this->feeTaka === 0;
    }
}
