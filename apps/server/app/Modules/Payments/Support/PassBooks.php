<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Time\Clock;
use App\Modules\Payments\Contracts\BookingDebts;
use App\Modules\Payments\Contracts\DiscountParts;
use App\Modules\Payments\Contracts\PassDeal;
use App\Modules\Payments\Models\DoctorEarning;
use LogicException;

/**
 * The books of a pass (P9, P9b, P10): the share of the first doctor ends, the new doctor gets theirs, our line takes the rest. Used by the
 * checkout when the difference was paid now, and by PassMoneyDesk. The caller holds the rows 1 to 7.
 */
final class PassBooks
{
    public function __construct(
        private readonly BookingDebts $bookings,
        private readonly ConsultMoneyReader $reader,
        private readonly Postings $postings,
        private readonly Clock $clock,
    ) {}

    /**
     * What the booking stands at before the pass, under the locks 9 to 13. A consult that cost nothing has no share, and nobody loses one.
     *
     * @throws PaymentProblem share_released (409): the consult was, and nothing of it can be given to another doctor. by_the_hour (409): it is of
     *                        the queue of the doctors on duty, nobody has a share of it
     */
    public function read(PassDeal $deal): ConsultMoney
    {
        $booking = $this->bookings->lock($deal->bookingId) ?? throw new LogicException("pass {$deal->id} has no booking");
        $money = $this->reader->read($booking);
        if ($money->earning === null && $deal->oldTaka > 0) {
            throw new PaymentProblem('by_the_hour');
        }
        if ($money->earning?->released_at !== null) {
            throw new PaymentProblem('share_released');
        }

        return $money;
    }

    /**
     * The same question without a lock, for a page and before money is taken: the word of read(), or null when the consult can go on.
     *
     * @return 'by_the_hour'|'share_released'|null
     */
    public static function whyNot(PassDeal $deal): ?string
    {
        $share = DoctorEarning::query()->where('booking_id', $deal->bookingId)->where('kind', 'consult')->whereNull('ended_at')->first(['id', 'released_at']);

        return match (true) {
            $share === null => $deal->oldTaka > 0 ? 'by_the_hour' : null,
            $share->released_at !== null => 'share_released',
            default => null,
        };
    }

    /** The whole price with the new doctor, before our discounts: our service charge of the first payment stays as it was. */
    public function newPriceTaka(PassDeal $deal, ConsultMoney $money): int
    {
        return $deal->newTaka + $money->chargeTaka;
    }

    /** A discount never pays more than the new price: so much of it goes back (plan-WP-14 decision 5). */
    public function discountsOff(PassDeal $deal, ConsultMoney $money): DiscountParts
    {
        return $money->discounts->first(max(0, $money->discounts->total() - $this->newPriceTaka($deal, $money)));
    }

    public function newShare(PassDeal $deal, ConsultMoney $money): ConsultShare
    {
        $ours = $money->doctorShares ? $money->discounts->minus($this->discountsOff($deal, $money))->total() : 0;

        return new ConsultShare($deal->newDoctorId, PriceLines::shareOf($deal->newTaka - $ours, $deal->platformFeeBp, $money->passThrough), $money->passThrough);
    }

    /**
     * One entry and two rows of earnings.
     *
     * @param  ConsultMoney  $money  of read(), so without the difference that is just being paid
     * @param  array<string, int>  $dues  login that owes => taka
     * @return string|null null: nobody paid or gets anything (a consult without a price)
     */
    public function move(PassDeal $deal, ConsultMoney $money, array $dues = [], ?Purse $paid = null, ?MoneyBack $back = null): ?string
    {
        $earning = $money->earning;
        $first = new ConsultShare($earning?->doctor_id, $money->shareLeftTaka(), $money->passThrough);
        $new = $this->newShare($deal, $money);
        $moves = $first->taka + $new->taka + array_sum($dues) + ($paid?->total() ?? 0) + ($back?->total() ?? 0);
        $entryId = $moves === 0 ? null : $this->postings->doctorChanged($deal->id, $first, $new, $money->leftToUsTaka(), $dues, $paid, $back);

        $earning?->forceFill(['clawed_back_taka' => $earning->share_taka, 'ended_at' => $this->clock->now()])->save();
        DoctorEarning::query()->create([
            'doctor_id' => $deal->newDoctorId, 'kind' => 'consult', 'booking_id' => $deal->bookingId, 'share_taka' => $new->taka,
            'earned_at' => $this->clock->now(), 'posted_entry_id' => $new->taka === 0 ? null : $entryId,
        ]);

        return $entryId;
    }
}
