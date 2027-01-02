<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Models\User;
use App\Modules\Payments\Models\Checkout;

/**
 * What was paid for a talk with a doctor and has not gone back, for a page that says how to ask for it (plan-WP-13 decision 26). Only the
 * login that paid can ask, so nobody else gets the address. Nothing goes back by itself here.
 */
final readonly class PaidChatMoney
{
    public function __construct(private OwnPayments $payments) {}

    /** @return array{taka: int, paymentUrl: string|null, isAsked: bool}|null null: nobody paid money, or all of it went back */
    public function of(User $reader, string $checkoutId): ?array
    {
        $basket = Checkout::query()->with('payer')->find($checkoutId);
        $payment = $basket?->payer === null ? null : $this->payments->open($basket->payer, $checkoutId);
        if ($payment === null || ! $payment->mayAsk()) {
            return null;
        }
        $isPayer = $basket->payer_user_id === $reader->id;

        return [
            'taka' => $payment->totalTaka,
            'paymentUrl' => $isPayer && $reader->can('payments.refunds.request') ? PayAddress::payment($checkoutId) : null,
            'isAsked' => $isPayer && $this->payments->lastRequest($checkoutId)?->status === 'open',
        ];
    }
}
