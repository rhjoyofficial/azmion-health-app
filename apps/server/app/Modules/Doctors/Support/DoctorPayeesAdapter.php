<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Foundation\Support\SecurityNotices;
use App\Modules\Payments\Contracts\DoctorPayee;
use App\Modules\Payments\Contracts\DoctorPayees;
use App\Modules\Payments\Contracts\PayoutAccount;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Lends the doctors to the money (plan-WP-13 decisions 38 to 40): who gets it, on which account, and since when that account stands. */
final readonly class DoctorPayeesAdapter implements DoctorPayees
{
    public function __construct(private DoctorDisplayName $names, private AuditLogger $audit, private Clock $clock) {}

    public function doctorOf(string $userId): ?string
    {
        $id = Doctor::query()->where('user_id', $userId)->whereNull('erased_at')->value('id');

        return is_string($id) ? $id : null;
    }

    public function of(array $doctorIds): array
    {
        $doctors = Doctor::query()->whereKey(array_values(array_unique($doctorIds)))->orderBy('id')->get();
        $names = $this->names->namesFor(array_values($doctors->pluck('user_id')->map(strval(...))->all()));

        $payees = [];
        foreach ($doctors as $doctor) {
            $payees[$doctor->id] = new DoctorPayee(
                doctorId: $doctor->id,
                userId: $doctor->user_id,
                name: $names[$doctor->user_id] ?? '',
                account: PayoutAccount::read($doctor->payout_account_enc),
                accountChangedAt: CarbonImmutable::make($doctor->payout_account_changed_at),
                hasLeft: $doctor->status === DoctorStatus::Left->value,
                recoveredBy: array_values(array_filter([$doctor->phone_changed_by, $doctor->second_step_reset_by])),
                phoneMovedAt: CarbonImmutable::make($doctor->phone_changed_at),
            );
        }

        return $payees;
    }

    public function left(): array
    {
        return LeftDoctorData::waiting();
    }

    public function hasWorkingData(string $doctorId): bool
    {
        return LeftDoctorData::isHere($doctorId);
    }

    public function lock(array $doctorIds): array
    {
        $doctorIds = array_values(array_unique($doctorIds));
        sort($doctorIds, SORT_STRING);
        foreach ($doctorIds as $id) {
            // A real write: at REPEATABLE READ whoever waited here starts again with a fresh view.
            DB::update('UPDATE doctors SET updated_at = updated_at WHERE id = ?::uuid', [$id]);
        }

        return $this->of($doctorIds);
    }

    public function changeAccountOfOneWhoLeft(string $doctorId, PayoutAccount $account): void
    {
        $doctor = Doctor::query()->whereKey($doctorId)->where('status', DoctorStatus::Left->value)->whereNull('erased_at')->firstOrFail();
        if (! LeftDoctorData::isHere($doctorId)) {
            throw new LogicException("the working data of doctor {$doctorId} is gone, and with it the place for an account");
        }
        $before = ['payout_account_changed_at' => $doctor->payout_account_changed_at];
        $doctor->forceFill(['payout_account_enc' => $account->toText(), 'payout_account_changed_at' => $this->clock->now()])->save();
        $this->audit->audit('doctor.payout_account_changed', $doctor, $before, ['payout_account_changed_at' => $doctor->payout_account_changed_at, 'kind' => $account->method]);
        SecurityNotices::sendAfterCommit(User::query()->findOrFail($doctor->user_id), 'security.payout_account_changed');
    }
}
