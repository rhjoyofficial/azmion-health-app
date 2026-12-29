<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Models\User;
use App\Modules\Payments\Contracts\RefundRequestDoor;
use App\Modules\Payments\Enums\CheckoutStatus;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Http\Support\MoneyAddress;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\RefundRequest;
use Illuminate\Support\Facades\Gate;

/** Where a colleague writes down that a patient wants money back for this consult (plan-WP-13 decision 26). The press asks again. */
final readonly class AskForPayerDoor implements RefundRequestDoor
{
    public function __construct(private TwoPeople $people) {}

    public function of(User $colleague, string $bookingId): ?string
    {
        if (! Gate::forUser($colleague)->allows('payments.refunds.request')) {
            return null;
        }
        $basket = Checkout::query()->where('purpose_type', 'booking')->where('purpose_id', $bookingId)->whereIn('status', CheckoutStatus::BOUGHT)
            ->whereColumn('refunded_taka', '<', 'money_paid_taka')->first();
        if ($basket === null || RefundRequest::query()->where('checkout_id', $basket->id)->where('status', 'open')->exists()
            || $this->people->isOwn($colleague, $basket->payer_user_id, $basket->person_id)) {
            return null;
        }

        return MoneyAddress::askForPayer($basket->id);
    }

    public function byHand(User $colleague, string $bookingId): ?string
    {
        if (! Gate::forUser($colleague)->allows(MoneyRights::HAND_REFUND)) {
            return null;
        }
        $payment = Payment::query()->where('status', PaymentStatus::Paid->value)
            ->whereIn('checkout_id', Checkout::query()->select('id')->where('purpose_type', 'booking')->where('purpose_id', $bookingId)->whereIn('status', CheckoutStatus::BOUGHT))
            ->orderByDesc('id')->value('id');

        return is_string($payment) ? MoneyAddress::payment($payment) : null;
    }
}
