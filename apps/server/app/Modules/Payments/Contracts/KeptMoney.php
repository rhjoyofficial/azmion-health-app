<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

use App\Modules\Payments\Models\Checkout;
use Illuminate\Support\Facades\DB;

/**
 * What we have kept until now of the money that a paid basket brought, for whoever counts by it (plan-WP-14 decision 6): card and wallet, without
 * old debts that were paid with it. A refund counts from its decision on. Read now, never kept.
 */
final readonly class KeptMoney
{
    private function __construct(public string $basketId, public string $payerId, public ?string $bookingId, public int $taka) {}

    /**
     * @param  list<string>  $basketIds
     * @return array<string, self> by basket
     */
    public static function of(array $basketIds): array
    {
        return Checkout::query()->whereKey($basketIds)->get()->mapWithKeys(static fn (Checkout $row): array => [$row->id => new self($row->id, $row->payer_user_id,
            $row->purpose_type === 'booking' ? $row->purpose_id : null,
            in_array($row->status, ['paid', 'partially_refunded'], true) ? max(0, $row->money_paid_taka - $row->dues_added_taka - $row->refunded_taka) : 0)])->all();
    }

    /**
     * The same, and nobody gives anything of it back until the caller is done.
     *
     * @param  list<string>  $basketIds
     * @return array<string, self> by basket
     */
    public static function lock(array $basketIds): array
    {
        sort($basketIds);
        // Written without a change, not only locked (repo CLAUDE.md).
        foreach ($basketIds as $id) {
            DB::update('UPDATE checkouts SET updated_at = updated_at WHERE id = ?', [$id]);
        }

        return self::of($basketIds);
    }
}
