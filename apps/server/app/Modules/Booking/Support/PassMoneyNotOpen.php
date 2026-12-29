<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Models\User;
use App\Modules\Payments\Contracts\PassMoney;
use App\Modules\Payments\Support\StartedPayment;

/**
 * Stands where WP-13b's PassMoney comes. Without it nobody works out a fee difference, so ActForDoctor gives nobody to another doctor
 * (`pass_not_open`). A cancel and another time need no money of a pass and work without it. It goes when 13b is joined.
 */
final class PassMoneyNotOpen implements PassMoney
{
    public function offer(string $interventionId, User $payer): array
    {
        throw new BookingProblem('pass_not_open');
    }

    public function pay(string $interventionId, User $payer, bool $useWallet, int $shownTaka, bool $insteadOfAnother = false): StartedPayment
    {
        throw new BookingProblem('pass_not_open');
    }

    public function settle(string $interventionId, User $payer): void
    {
        throw new BookingProblem('pass_not_open');
    }

    public function credit(string $interventionId): void
    {
        throw new BookingProblem('pass_not_open');
    }

    public function lapse(string $interventionId): void {}
}
