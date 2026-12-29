<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Modules\Payments\Contracts\DoctorPayouts;
use App\Modules\Payments\Models\PayoutHold;
use App\Modules\Payments\Models\WithdrawalRequest;

final class PayoutsUnderWay implements DoctorPayouts
{
    public const array OPEN = ['requested', 'approved', 'in_payout'];

    public function isUnderWay(string $doctorId): bool
    {
        return WithdrawalRequest::query()->where('doctor_id', $doctorId)->whereIn('status', self::OPEN)->exists();
    }

    public function isStoppedAfterRecovery(string $doctorId): bool
    {
        return PayoutHold::query()->where('doctor_id', $doctorId)->where('reason', PayoutHold::RECOVERY)->whereNull('lifted_at')->exists();
    }
}
