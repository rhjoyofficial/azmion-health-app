<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Ui\WaitingWork;
use App\Models\User;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use Illuminate\Database\Eloquent\Builder;

/**
 * The held payments that wait for a person: the number beside "Money" in the menu, and the same one on the first page of money. Another sum
 * or currency than ours has no clock, so without somebody of finance that money never goes back.
 */
final class HeldMoneyWaits implements WaitingWork
{
    /** @return Builder<Payment> */
    public static function query(): Builder
    {
        return Payment::query()->where('status', PaymentStatus::OnHold->value);
    }

    public function waitingFor(User $staff): array
    {
        return $staff->can('payments.ledger.read') && $staff->can(MoneyRights::OF_KIND['held_payment']) ? ['money' => self::query()->count()] : [];
    }
}
