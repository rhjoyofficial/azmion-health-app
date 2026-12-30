<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Settings\SettingsService;
use App\Modules\Payments\Contracts\BookingDebt;
use App\Modules\Payments\Contracts\BookingDebts;
use App\Modules\Payments\Enums\CheckoutStatus;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Models\RefundRequest;
use Illuminate\Database\Eloquent\Collection;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** What asking for a refund by hand and agreeing to one have in common: the locks in their order, the sums, and the answer to the patient. */
final class HandRefundDesk
{
    public function __construct(
        private readonly TwoPeople $people,
        private readonly BookingDebts $bookings,
        private readonly ConsultMoneyReader $reader,
        private readonly SettingsService $settings,
    ) {}

    /** The consult that this basket paid for. */
    public function bookingOf(string $checkoutId): string
    {
        return Checkout::query()->whereKey($checkoutId)->where('purpose_type', 'booking')->whereIn('status', CheckoutStatus::BOUGHT)->first()->purpose_id
            ?? throw new NotFoundHttpException;
    }

    /**
     * Rows 2, 5 and 9 to 13 of the lock order.
     *
     * @param  array<int, string>  $deciding  the rows that are decided now and do not count
     * @return array{0: BookingDebt, 1: ConsultMoney}
     *
     * @throws PaymentProblem due_in_basket, left_changed (409)
     */
    public function lock(string $bookingId, array $deciding = []): array
    {
        $held = $this->reader->payersOf($bookingId);
        $this->people->lockPayers($held);
        $debt = $this->bookings->lock($bookingId) ?? throw new NotFoundHttpException;
        $money = $this->reader->lock($debt, $deciding) ?? throw new PaymentProblem('due_in_basket');
        if (array_diff(self::payers($money), $held) !== []) {
            // Paid by one more login between our look and the lock.
            throw new PaymentProblem('left_changed', facts: ['left_taka' => self::leftTaka($money)]);
        }

        return [$debt, $money];
    }

    /** What can still go back for this consult, an open due included; 0 when no money is left. */
    public static function leftTaka(ConsultMoney $money): int
    {
        return $money->paidNetTaka() === 0 ? 0 : $money->paidNetTaka() + $money->owedTaka();
    }

    /** @return list<string> */
    public static function payers(ConsultMoney $money): array
    {
        return array_values(array_unique(array_column($money->baskets, 'payerId')));
    }

    /**
     * The same money with the baskets in the order of what was asked for: first those of the rows that wait, each up to its sum, then the
     * rest. So a yes gives back to the logins that the second person saw, also when a due was paid by somebody else meanwhile.
     *
     * @param  Collection<int, Refund>  $asked
     * @return array{0: ConsultMoney, 1: int} and how much may leave at most
     */
    public static function askedFirst(ConsultMoney $money, Collection $asked): array
    {
        $first = $rest = [];
        foreach ($money->baskets as $basket) {
            $room = min($basket->roomTaka, (int) $asked->where('checkout_id', $basket->checkoutId)->sum('amount_taka'));
            $card = min($room, $basket->cardLeftTaka);
            $first[] = new PaidBasket($basket->checkoutId, $basket->payerId, $room, $basket->paymentId, $card);
            $rest[] = new PaidBasket($basket->checkoutId, $basket->payerId, $basket->roomTaka - $room, $basket->paymentId, $basket->cardLeftTaka - $card);
        }

        return [new ConsultMoney($money->priceTaka, $money->passThrough, [...$first, ...$rest], $money->dues, $money->earning, $money->chargeTaka), array_sum(array_column($first, 'roomTaka'))];
    }

    /** Which part of the price goes back, in hundredths of a percent. */
    public static function shareOf(int $taka, int $priceTaka): int
    {
        return $priceTaka === 0 ? 10000 : min(10000, intdiv($taka * 10000, $priceTaka));
    }

    /** Decision 23: a setting of `wallet` takes the choice away, but not from a person who has no use for a wallet any more. */
    public function goesToCard(BookingDebt $debt): bool
    {
        return ! $debt->personIsBookable || $this->settings->enum('refunds.destination') !== 'wallet';
    }

    /**
     * The patient asked for money back for this basket, and here it is: that is the answer.
     *
     * @param  list<Refund>  $rows
     */
    public function answerRequest(string $checkoutId, array $rows): void
    {
        foreach ($rows as $row) {
            if ($row->checkout_id === $checkoutId) {
                RefundRequest::query()->where('checkout_id', $checkoutId)->where('status', 'open')->update(['status' => 'answered', 'refund_id' => $row->id]);
            }
        }
    }
}
