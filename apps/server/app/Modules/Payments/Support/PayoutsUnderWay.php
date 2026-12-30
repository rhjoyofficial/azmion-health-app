<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Modules\Payments\Actions\Payouts\LeftAccount;
use App\Modules\Payments\Contracts\DoctorPayouts;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Models\PayoutHold;
use App\Modules\Payments\Models\WithdrawalRequest;

final class PayoutsUnderWay implements DoctorPayouts
{
    public const array OPEN = ['requested', 'approved', 'in_payout'];

    public function __construct(private readonly DoctorBalance $balance) {}

    public function isUnderWay(string $doctorId): bool
    {
        return WithdrawalRequest::query()->where('doctor_id', $doctorId)->whereIn('status', self::OPEN)->exists();
    }

    public function isOwedMoney(string $doctorId): bool
    {
        return $this->isUnderWay($doctorId) || $this->balance->waiting($doctorId) > 0 || $this->balance->ready($doctorId) > 0 || $this->balance->inPayout($doctorId) > 0;
    }

    public function isStoppedAfterRecovery(string $doctorId): bool
    {
        return PayoutHold::query()->where('doctor_id', $doctorId)->where('reason', PayoutHold::RECOVERY)->whereNull('lifted_at')->exists();
    }

    public function forgetAskedAccount(string $doctorId): void
    {
        MoneyApproval::query()->where('kind', LeftAccount::KIND)->where('subject_id', $doctorId)->where('status', 'pending')->update(['status' => 'expired', 'account_enc' => null]);
    }
}
