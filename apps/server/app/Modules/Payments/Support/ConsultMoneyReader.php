<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Modules\Payments\Contracts\BookingDebt;
use App\Modules\Payments\Enums\CheckoutStatus;
use App\Modules\Payments\Enums\RefundStatus;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\DoctorEarning;
use App\Modules\Payments\Models\PatientDue;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/** Locks the money rows of one booking (9 to 13 of the lock order) and reads what it stands at. The booking itself is locked before. */
final class ConsultMoneyReader
{
    public function __construct(private readonly Baskets $baskets) {}

    /**
     * The logins that paid for this booking, or for a due of it: read without a lock, so that they can be held before the booking is.
     *
     * @return list<string>
     */
    public function payersOf(string $bookingId): array
    {
        return array_values(Checkout::query()->whereIn('status', CheckoutStatus::BOUGHT)
            ->where(static fn ($query) => $query->where(static fn ($own) => $own->where('purpose_type', 'booking')->where('purpose_id', $bookingId))
                ->orWhereIn('id', PatientDue::query()->select('paid_checkout_id')->where('booking_id', $bookingId)->where('status', 'paid')))
            ->distinct()->pluck('payer_user_id')->all());
    }

    /**
     * @param  array<int, string>  $without  refund rows that are being decided now and do not count
     * @return ConsultMoney|null null: not now. A due of this booking lies in a basket at the bank, or was paid a moment ago; the debt waits
     */
    public function lock(BookingDebt $booking, array $without = []): ?ConsultMoney
    {
        $own = Checkout::query()->where('purpose_type', 'booking')->where('purpose_id', $booking->bookingId)->whereIn('status', CheckoutStatus::BOUGHT)->pluck('id')->all();
        $elsewhere = PatientDue::query()->where('booking_id', $booking->bookingId)->where('status', 'paid')->pluck('paid_checkout_id')->all();
        $baskets = $this->baskets->lock([...$own, ...$elsewhere]);

        $dues = PatientDue::query()->where('booking_id', $booking->bookingId)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        if ($dues->contains(static fn (PatientDue $due): bool => $due->status === 'open' && $due->in_checkout_id !== null)
            || $dues->contains(static fn (PatientDue $due): bool => $due->status === 'paid' && ! $baskets->has((string) $due->paid_checkout_id))) {
            return null;
        }
        $payments = $this->baskets->lockPayments($baskets->modelKeys());
        $refunds = $this->baskets->lockRefunds($baskets->modelKeys())
            ->filter(static fn (Refund $refund): bool => in_array($refund->status, RefundStatus::LIVE, true) && ! in_array($refund->id, $without, true));
        $earning = DoctorEarning::query()->where('booking_id', $booking->bookingId)->where('kind', 'consult')->whereNull('ended_at')->lockForUpdate()->first();

        $first = $baskets->first(static fn (Checkout $basket): bool => in_array($basket->id, $own, true));
        $charge = $first === null ? 0 : (int) DB::table('checkout_lines')->where('checkout_id', $first->id)->where('kind', 'platform_fee')->sum('amount_taka');

        return new ConsultMoney(
            $booking->feeTaka + $charge,
            $first?->money_model === PriceLines::PASS_THROUGH,
            array_values($baskets->map(fn (Checkout $basket): PaidBasket => $this->basket($basket, $booking->bookingId, $dues, $payments, $refunds))->all()),
            $dues->where('status', 'open'),
            $earning,
        );
    }

    /**
     * @param  Collection<string, PatientDue>  $dues
     * @param  Collection<string, Payment>  $payments
     * @param  Collection<string, Refund>  $refunds  the live ones
     */
    private function basket(Checkout $basket, string $bookingId, Collection $dues, Collection $payments, Collection $refunds): PaidBasket
    {
        // Unused money of the basket is not part of it: it goes back by itself and is capped by its own payment.
        $payment = $payments->first(static fn (Payment $one): bool => $one->checkout_id === $basket->id && $one->paid_at !== null && ! $one->late_after_hold);
        $ofBasket = $refunds->filter(static fn (Refund $one): bool => $one->checkout_id === $basket->id
            && ($one->payment_id === null || $payments->get($one->payment_id)?->late_after_hold !== true));

        $paid = ($basket->purpose_type === 'booking' && $basket->purpose_id === $bookingId ? $basket->subtotal_taka : 0)
            + (int) $dues->where('paid_checkout_id', $basket->id)->sum('owed_taka');

        return new PaidBasket($basket->id, $basket->payer_user_id, $paid - (int) $ofBasket->where('booking_id', $bookingId)->sum('amount_taka'),
            $payment?->id, $payment === null ? 0 : $payment->amount_taka - (int) $ofBasket->sum('from_payment_taka'));
    }
}
