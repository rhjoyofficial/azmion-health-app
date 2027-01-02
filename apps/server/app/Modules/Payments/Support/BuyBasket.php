<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Time\Clock;
use App\Modules\Payments\Contracts\Discounts;
use App\Modules\Payments\Contracts\PassDeals;
use App\Modules\Payments\Contracts\PurposeFacts;
use App\Modules\Payments\Contracts\SaleFacts;
use App\Modules\Payments\Enums\CheckoutStatus;
use App\Modules\Payments\Events\CheckoutPaid;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\DoctorEarning;
use App\Modules\Payments\Models\PatientDue;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Line S7 of plan-WP-13: what the basket is for was given, so the basket is paid. The dues take their part of the purse first (P11), the
 * consult the rest (P2, P3), and the doctor's share gets its row. Used with the bank by SettlePayment and without it by StartPayment.
 */
final class BuyBasket
{
    public function __construct(private readonly Postings $postings, private readonly PassBooks $books, private readonly PassDeals $passes, private readonly Discounts $discounts, private readonly MoneyNotices $notices, private readonly Clock $clock) {}

    /**
     * Inside the transaction that confirmed the purpose, with the basket and its dues locked.
     *
     * @param  Collection<string, PatientDue>  $dues  those of the basket, open
     * @return string|null the entry of the payment or of the share; null when nothing was paid (a price of 0)
     */
    public function handle(Checkout $basket, PurposeFacts $facts, Collection $dues, Purse $purse): ?string
    {
        $paid = $purse->total();
        $ofDue = null;
        foreach ($dues as $due) {
            $ofDue = $this->postings->duePaid($due->id, $due->payer_user_id, $due->owed_taka, $purse);
            $due->forceFill(['status' => 'paid', 'paid_checkout_id' => $basket->id, 'settled_entry_id' => $ofDue, 'in_checkout_id' => null])->save();
            if ($due->payer_user_id !== $basket->payer_user_id) {
                [$ownerId, $id] = [$due->payer_user_id, $due->id];
                DB::afterCommit(fn () => $this->notices->wallet($ownerId, MoneyNotices::DUE_PAID, $id, 'patient_due'));
            }
        }
        $entryId = match (true) {
            $facts->sale !== null => $this->sale($basket, $facts->sale, $purse),
            in_array($basket->purpose_type, ['booking', 'doctor_chat'], true) => $this->consult($basket, $facts, $purse),
            // A due that is paid alone is all there is to it.
            $basket->purpose_type === FeeDifferencePurpose::TYPE => $basket->subtotal_taka === 0 ? $ofDue : $this->difference($basket, $purse),
            default => throw new LogicException("no entry is known for the purpose {$basket->purpose_type}"),
        };
        $this->discounts->spend($basket->id);
        if (! $purse->isEmpty()) {
            throw new LogicException("basket {$basket->id} was paid with {$purse->total()} taka more than it costs");
        }

        $this->close($basket, $paid);

        return $entryId;
    }

    /** Bought with this much. The papers and the notice follow after the commit. */
    public function close(Checkout $basket, int $paid): void
    {
        $basket->forceFill(['status' => ($paid === 0 ? CheckoutStatus::Free : CheckoutStatus::Paid)->value, 'money_paid_taka' => $paid])->save();
        $checkoutId = $basket->id;
        DB::afterCommit(static fn () => CheckoutPaid::dispatch($checkoutId));
    }

    /** P9b: the booking has moved a moment ago (PassDeals::accept), its money moves now. */
    private function difference(Checkout $basket, Purse $purse): string
    {
        $pass = $this->passes->find($basket->purpose_id) ?? throw new LogicException("basket {$basket->id} is for a pass that is gone");
        $entryId = $this->books->move($pass, $this->books->read($pass), paid: $purse) ?? throw new LogicException("basket {$basket->id} was paid and moved nothing");
        $this->passes->settled($pass->id, match (true) {
            $basket->total_taka === 0 => 'wallet',
            $basket->wallet_used_taka === 0 => 'paid_now',
            default => 'wallet_and_paid',
        }, checkoutId: $basket->id);

        return $entryId;
    }

    /** An order at a partner: its part and ours in one entry. The order keeps the same share (CheckoutPurpose::confirm). */
    private function sale(Checkout $basket, SaleFacts $sale, Purse $purse): ?string
    {
        $price = $basket->subtotal_taka;

        return $price === 0 ? null : $this->postings->sale($basket->id, $price, $purse, $sale->partnerId, $sale->partnerTaka($price));
    }

    private function consult(Checkout $basket, PurposeFacts $facts, Purse $purse): ?string
    {
        $list = $basket->subtotal_taka;
        if ($list === 0) {
            return null;
        }
        $passThrough = $basket->money_model === PriceLines::PASS_THROUGH;
        $discounts = BasketDiscounts::of($basket);
        $taka = PriceLines::doctorTaka($facts, $basket->money_model, $basket->discount_borne_by === PriceLines::SHARED ? $discounts->total() : 0);
        $share = $facts->byTheHour ? ConsultShare::none() : new ConsultShare($facts->doctorId, $taka, $passThrough);
        $entryId = $this->postings->consultPaid($basket->id, $list, $purse, $share, $discounts);
        if ($share->doctorId !== null) {
            DoctorEarning::query()->create([
                'doctor_id' => $share->doctorId, 'kind' => 'consult', 'booking_id' => $basket->purpose_id, 'share_taka' => $share->taka,
                'earned_at' => $this->clock->now(), 'posted_entry_id' => $share->taka === 0 ? null : $entryId,
            ]);
        }

        return $entryId;
    }
}
