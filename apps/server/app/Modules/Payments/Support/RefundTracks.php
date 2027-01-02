<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Models\User;
use App\Modules\Payments\Enums\RefundStatus;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\Refund;
use Illuminate\Support\Collection;

/**
 * Where the money that goes back is, read from the refunds themselves. The page of the payment and the page of what was bought both ask
 * here, so that neither says "sent back" while the other says "next we send it to the bank".
 */
final readonly class RefundTracks
{
    public function __construct(private OwnPayments $payments) {}

    /**
     * For many baskets at once: has everything arrived that goes back for it? A basket that nothing goes back for is not in the answer.
     *
     * @param  list<string>  $checkoutIds
     * @return array<string, bool> by basket
     */
    public function hasArrived(array $checkoutIds): array
    {
        $arrived = [];
        foreach (self::live(Refund::query()->whereIn('checkout_id', $checkoutIds)->get())->groupBy('checkout_id') as $checkoutId => $rows) {
            $arrived[(string) $checkoutId] = $rows->every(static fn (Refund $one): bool => $one->status === RefundStatus::Succeeded->value);
        }

        return $arrived;
    }

    /**
     * The refunds of one basket as its payer reads them; nobody else learns how somebody paid.
     *
     * @return list<array<string, mixed>> RefundTrack
     */
    public function ofPayer(User $viewer, ?string $checkoutId): array
    {
        $basket = $checkoutId === null ? null : Checkout::query()->where('payer_user_id', $viewer->id)->with('refunds')->find($checkoutId);
        if ($basket === null) {
            return [];
        }
        $netted = $this->payments->netted($basket->refunds, $viewer->id);

        // "Into my wallet instead" is on the page of the payment.
        return array_values(self::live($basket->refunds)->sortBy('id')->map(static fn (Refund $one): array => [...self::row($one, $netted[$one->id] ?? 0), 'leavesAt' => null, 'toWalletUrl' => null])->all());
    }

    /** @return array{id: string, status: string, reason: string, backTaka: int, walletTaka: int, nettedTaka: int, decidedAt: string, doneAt: string|null} */
    public static function row(Refund $refund, int $nettedTaka): array
    {
        return [
            'id' => $refund->id,
            'status' => $refund->status,
            'reason' => $refund->reason_code,
            'backTaka' => $refund->amount_taka,
            'walletTaka' => $refund->wallet_taka,
            'nettedTaka' => $nettedTaka,
            'decidedAt' => $refund->created_at->toIso8601ZuluString(),
            'doneAt' => $refund->status === RefundStatus::Succeeded->value ? $refund->completed_at?->toIso8601ZuluString() : null,
        ];
    }

    /**
     * The last try of a chain says where the money is; a "no" promises nothing (as in BookingMoneyBack).
     *
     * @param  Collection<int, Refund>  $rows
     * @return Collection<int, Refund>
     */
    private static function live(Collection $rows): Collection
    {
        return $rows->whereNotIn('id', $rows->pluck('retry_of_id')->filter()->all())->where('status', '!=', RefundStatus::Rejected->value)->values();
    }
}
