<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Modules\Booking\Contracts\BackSum;
use App\Modules\Booking\Contracts\MoneyBack;
use App\Modules\Payments\Contracts\DiscountParts;
use App\Modules\Payments\Contracts\Discounts;
use App\Modules\Payments\Enums\CheckoutStatus;
use App\Modules\Payments\Enums\RefundStatus;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\PatientDue;
use App\Modules\Payments\Models\Refund;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Reads the refunds and dues of bookings for the pages of the Booking module; no lock, and the same few questions for one or for a page of them. */
final class BookingMoneyBack implements MoneyBack
{
    public function __construct(private readonly Discounts $discounts) {}

    public function of(array $bookingIds): array
    {
        // Put in order here: a sort in the query would tempt the database away from the index of the booking.
        $rows = Refund::query()->whereIn('booking_id', $bookingIds)->get()->sortBy('id');
        $netted = PatientDue::query()->whereIn('booking_id', $bookingIds)->where('netted_taka', '>', 0)->groupBy('booking_id')
            ->selectRaw('booking_id, sum(netted_taka) AS taka')->pluck('taka', 'booking_id');
        // The last try of a chain says where the money is; a "no" promises nothing.
        $live = $rows->whereNotIn('id', $rows->pluck('retry_of_id')->filter()->all())->where('status', '!=', RefundStatus::Rejected->value)->groupBy('booking_id');

        $sums = [];
        foreach ($live->keys()->merge($netted->keys())->unique() as $bookingId) {
            $all = $live->get($bookingId) ?? new Collection;
            $decided = $all->where('status', '!=', RefundStatus::Requested->value);
            $sums[(string) $bookingId] = new BackSum(
                backTaka: (int) $decided->sum('amount_taka'),
                walletTaka: (int) $decided->sum('wallet_taka'),
                nettedTaka: (int) ($netted[$bookingId] ?? 0),
                isAsked: $decided->count() < $all->count(),
                isGiven: $decided->isNotEmpty() && $decided->every(static fn (Refund $one): bool => $one->status === RefundStatus::Succeeded->value),
                reason: $decided->first()?->reason_code,
                decidedAt: $decided->first()?->created_at,
            );
        }

        return $sums;
    }

    /** The same sum as SettleBookingDebts, read without its locks: paid and not given back yet, against the price that is left. */
    public function offered(array $shares): array
    {
        if ($shares === []) {
            return [];
        }
        $ids = array_keys($shares);
        $baskets = Checkout::query()->where('purpose_type', 'booking')->whereIn('purpose_id', $ids)->whereIn('status', CheckoutStatus::BOUGHT)
            ->orderBy('id')->get()->groupBy('purpose_id');
        // The difference of a pass, also when another login paid it than the one that paid the consult.
        $passed = DB::table('checkouts as c')->join('booking_interventions as i', 'i.id', '=', 'c.purpose_id')->where('c.purpose_type', FeeDifferencePurpose::TYPE)
            ->whereIn('i.booking_id', $ids)->whereIn('c.status', CheckoutStatus::BOUGHT)->groupBy('i.booking_id', 'c.payer_user_id')
            ->selectRaw('i.booking_id, c.payer_user_id, sum(c.subtotal_taka) AS taka')->get()->groupBy('booking_id');
        $charges = DB::table('checkout_lines')->whereIn('checkout_id', $baskets->map(static fn (Collection $own) => $own->first()->id)->values()->all())
            ->where('kind', 'platform_fee')->groupBy('checkout_id')->selectRaw('checkout_id, sum(amount_taka) AS taka')->pluck('taka', 'checkout_id');
        $dues = PatientDue::query()->whereIn('booking_id', $ids)->whereIn('status', ['open', 'paid'])->get(['booking_id', 'status', 'owed_taka', 'paid_checkout_id'])->groupBy('booking_id');
        // A due may have been paid in the basket of another booking, by another login.
        $duePayers = DB::table('checkouts')->whereIn('id', $dues->flatten(1)->pluck('paid_checkout_id')->filter()->unique()->values()->all())->pluck('payer_user_id', 'id');
        // Money that bought nothing goes back by itself and is no part of what was paid for the booking.
        $given = Refund::query()->from('refunds as r')->leftJoin('payments as p', 'p.id', '=', 'r.payment_id')->whereIn('r.booking_id', $ids)
            ->whereIn('r.status', RefundStatus::LIVE)->whereRaw('p.late_after_hold IS NOT TRUE')
            ->groupBy('r.booking_id')->selectRaw('r.booking_id, sum(r.amount_taka) AS taka')->pluck('taka', 'booking_id');

        $gone = $this->discounts->givenBack($baskets->flatten(1)->filter(static fn (Checkout $one): bool => BasketDiscounts::of($one)->total() > 0)
            ->map(static fn (Checkout $one): string => $one->id)->values()->all());

        $offers = [];
        foreach ($shares as $id => ['feeTaka' => $fee, 'bp' => $bp]) {
            $own = $baskets->get($id) ?? new Collection;
            $ofBooking = $dues->get($id) ?? new Collection;
            $differences = $passed->get($id) ?? new Collection;
            $first = $own->first();
            $discounts = $first === null ? 0 : BasketDiscounts::of($first)->total() - ($gone[$first->id]['shrunk'] ?? new DiscountParts)->total();
            $owed = (int) $ofBooking->where('status', 'open')->sum('owed_taka');
            $paid = (int) $own->sum(static fn (Checkout $one): int => $one->subtotal_taka - BasketDiscounts::of($one)->total()) + (int) $differences->sum('taka') + (int) $ofBooking->where('status', 'paid')->sum('owed_taka') - (int) ($given[$id] ?? 0);
            $back = RefundParts::ofRule(max(0, $fee + (int) ($charges[$first?->id] ?? 0) - $discounts), $bp, $paid, $owed)['back'];
            $payers = $own->pluck('payer_user_id')->merge($differences->pluck('payer_user_id'))->merge($ofBooking->where('status', 'paid')->map(static fn (PatientDue $due): ?string => $duePayers[$due->paid_checkout_id] ?? null));
            $offers[$id] = ['backTaka' => $back - min($back, $owed), 'dueTaka' => min($back, $owed), 'payerIds' => array_values($payers->filter()->unique()->all())];
        }

        return $offers;
    }
}
