<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Modules\Payments\Contracts\DiscountParts;
use App\Modules\Payments\Models\DoctorEarning;
use App\Modules\Payments\Models\PatientDue;
use Illuminate\Database\Eloquent\Collection;

/** What a booking stands at: paid, given back, still owed, our discounts, and the doctor's part of it. Read under the locks by ConsultMoneyReader. */
final readonly class ConsultMoney
{
    /**
     * @param  int  $priceTaka  the list price of now, our charge included and before our discounts
     * @param  list<PaidBasket>  $baskets
     * @param  Collection<string, PatientDue>  $dues  the open ones of this booking, oldest first
     * @param  DoctorEarning|null  $earning  null: the doctor is paid by the hour
     * @param  int  $chargeTaka  our charge in the price; it was paid with the booking, and no pass changes it
     * @param  DiscountParts  $discounts  what we pay of the price; a pass to a cheaper doctor may have made it smaller
     * @param  DiscountParts  $discountsBack  what of $discounts went back with refunds
     * @param  bool  $doctorShares  `payments.discount_borne_by` was `shared`: the doctor's part runs on the price without the discounts
     * @param  string|null  $basketId  the basket of the booking itself, on which the discounts stand
     */
    public function __construct(
        public int $priceTaka,
        public bool $passThrough,
        public array $baskets,
        public Collection $dues,
        public ?DoctorEarning $earning,
        public int $chargeTaka = 0,
        public DiscountParts $discounts = new DiscountParts,
        public DiscountParts $discountsBack = new DiscountParts,
        public bool $doctorShares = false,
        public ?string $basketId = null,
    ) {}

    /** @param list<PaidBasket> $baskets the same money, looked at in another order */
    public function withBaskets(array $baskets): self
    {
        return new self($this->priceTaka, $this->passThrough, $baskets, $this->dues, $this->earning, $this->chargeTaka, $this->discounts, $this->discountsBack, $this->doctorShares, $this->basketId);
    }

    /** Paid for it over all baskets, without what went back. */
    public function paidNetTaka(): int
    {
        return array_sum(array_column($this->baskets, 'roomTaka'));
    }

    public function owedTaka(): int
    {
        return (int) $this->dues->sum('owed_taka');
    }

    /** What it costs the patient: the price without what we pay of it. */
    public function patientPriceTaka(): int
    {
        return max(0, $this->priceTaka - $this->discounts->total());
    }

    /** What leaves us when $backTaka go back: an open due is closed first (decision 27). */
    public function leavingTaka(int $backTaka): int
    {
        return max(0, $backTaka - $this->owedTaka());
    }

    /** The share of the doctor without what was taken back. */
    public function shareLeftTaka(): int
    {
        return $this->earning === null ? 0 : $this->earning->share_taka - $this->earning->clawed_back_taka;
    }

    /** What this booking still leaves to us, our own discounts counted as money; more than that is goodwill ("our line", decision 17). */
    public function leftToUsTaka(): int
    {
        return max(0, $this->paidNetTaka() + $this->owedTaka() + $this->discountsLeft()->total() - $this->shareLeftTaka());
    }

    /** What of the discounts has not gone back. */
    public function discountsLeft(): DiscountParts
    {
        return $this->discounts->minus($this->discountsBack);
    }

    /** What goes back of each discount when a rule gives $bp of the consult back (plan-WP-14 decision 4). */
    public function discountsOfRule(int $bp): DiscountParts
    {
        return RefundParts::discountShare($this->discounts, $bp, 10000)->minus($this->discountsBack);
    }

    /**
     * A person gives $taka back: the same part of the discounts and of the list price goes with it. The last taka takes all that is left.
     *
     * @return array{base: int, discounts: DiscountParts} the base for the doctor's part, and what goes back of each discount
     */
    public function byHand(int $taka): array
    {
        $price = $this->patientPriceTaka();
        $stands = $this->paidNetTaka() + $this->owedTaka();
        if ($price === 0) {
            return ['base' => 0, 'discounts' => new DiscountParts];
        }
        // What is not the patient's any more: given back before, or waived.
        $gone = max(0, $price - $stands);
        $then = min($price, $gone + $taka);
        $left = $this->discountsLeft();
        $part = RefundParts::discountShare($this->discounts, $then, $price)->minus(RefundParts::discountShare($this->discounts, $gone, $price));

        return [
            'base' => RefundParts::share($this->priceTaka, $then, $price) - RefundParts::share($this->priceTaka, $gone, $price),
            'discounts' => $taka >= $stands ? $left : new DiscountParts(min($part->tierTaka, $left->tierTaka), min($part->couponTaka, $left->couponTaka), min($part->tokenTaka, $left->tokenTaka)),
        ];
    }

    /**
     * All that is left to the doctor goes back (LeftShare): a part of it is the patient's money, the rest our discounts, in the parts in which
     * they paid for the consult. Without a discount it is all money.
     *
     * @return array{taka: int, discounts: DiscountParts}
     */
    public function ofShareLeft(): array
    {
        $share = $this->shareLeftTaka();
        $left = $this->discountsLeft();
        if ($left->total() === 0) {
            return ['taka' => $share, 'discounts' => $left];
        }
        $before = min($this->priceTaka, $this->earning->base_taka ?? 0);
        $part = RefundParts::discountShare($this->discounts, min($this->priceTaka, $before + $share), $this->priceTaka)
            ->minus(RefundParts::discountShare($this->discounts, $before, $this->priceTaka));
        $part = $part->minus($part->minus($left))->first($share);
        // Half a taka up in one part may be missing in the other: never more money than the patient has in it.
        $part = $part->plus($left->minus($part)->first(max(0, $share - $part->total() - $this->paidNetTaka() - $this->owedTaka())));

        return ['taka' => $share - $part->total(), 'discounts' => $part];
    }

    public function share(): ConsultShare
    {
        return $this->earning === null ? ConsultShare::none()
            : new ConsultShare($this->earning->doctor_id, $this->earning->share_taka, $this->passThrough, $this->earning->released_at !== null);
    }
}
