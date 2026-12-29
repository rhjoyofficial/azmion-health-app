<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\Refund;
use Illuminate\Support\Collection;

/** One basket as its payer reads it: what came, and what goes back. */
final readonly class OwnPayment
{
    /**
     * @param  'under_way'|'held'|'unused'|'not_paid'|'paid'|'free'|'partially_refunded'|'refunded'  $state
     * @param  int  $totalTaka  all the money that came, also what was paid twice; before any came, the sum that was asked for
     * @param  int  $backTaka  what is decided to go back
     * @param  Collection<int, Refund>  $refunds  the last try of each, oldest first
     */
    public function __construct(public Checkout $basket, public string $state, public int $totalTaka, public int $backTaka, public Collection $refunds) {}

    /** Something was paid that has not gone back: the payer may ask for it. */
    public function mayAsk(): bool
    {
        return in_array($this->state, ['paid', 'partially_refunded'], true) && $this->basket->refunded_taka < $this->basket->money_paid_taka;
    }
}
