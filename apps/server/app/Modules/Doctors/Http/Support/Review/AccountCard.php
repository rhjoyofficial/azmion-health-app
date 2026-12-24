<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Support\Review;

use App\Core\Phone\BdPhone;
use App\Models\User;
use App\Modules\Doctors\Enums\RecoveryStep;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Support\DoctorRows;
use App\Modules\Doctors\Support\RecoveryPairRule;
use App\Modules\Foundation\Support\PermissionKeys;
use Illuminate\Support\Facades\DB;

/**
 * AD-12, the card "account" (plan-WP-11 decision 50): the sign-in number, always masked, both marks, whether the login is
 * locked, and what this reader may do. The contact phone stands here alone, for the call-back before a number is changed, so only for who may change it.
 */
final class AccountCard
{
    /** @return array<string, mixed>|null null without either key */
    public static function props(User $reader, string $doctorId): ?array
    {
        $mayChange = DoctorRows::staffHolds($reader, RecoveryStep::Phone->key());
        $mayReset = DoctorRows::staffHolds($reader, RecoveryStep::SecondStep->key());
        if (! $mayChange && ! $mayReset) {
            return null;
        }
        // Before the facts: a change between the two reads makes the save stale, never a save over something unseen.
        $phoneVersion = RecoveryPairRule::version($doctorId, RecoveryStep::Phone);
        $secondStepVersion = RecoveryPairRule::version($doctorId, RecoveryStep::SecondStep);
        $lockVersion = RecoveryPairRule::lockVersion($doctorId);
        $doctor = Doctor::query()->with('user')->findOrFail($doctorId);
        $number = $doctor->user?->phone_enc;
        [$changedBy, $resetBy] = [$doctor->getAttribute('phone_changed_by'), $doctor->getAttribute('second_step_reset_by')];
        $people = ReviewWords::people([$changedBy, $resetBy]);

        return [
            'signInPhoneMasked' => $number === null ? '' : BdPhone::mask($number),
            'contactPhone' => $mayChange ? $doctor->contact_phone : null,
            'recovery' => [
                'phoneChangedAt' => ReviewWords::time($doctor->getAttribute('phone_changed_at')),
                'phoneChangedBy' => $people[$changedBy ?? ''] ?? null,
                'secondStepResetAt' => ReviewWords::time($doctor->getAttribute('second_step_reset_at')),
                'secondStepResetBy' => $people[$resetBy ?? ''] ?? null,
            ],
            'lock' => $doctor->user?->status !== 'locked' ? null : [
                'since' => ReviewWords::time(DB::table('auth_events')->where('user_id', $doctor->user_id)->where('event', 'account_locked')->max('occurred_at')),
                'version' => $lockVersion,
                'unlock' => DoctorRows::staffHolds($reader, PermissionKeys::USERS_UNLOCK) ? ReviewWords::write("/admin/doctors/{$doctorId}/unlock") : null,
            ],
            'phoneVersion' => $phoneVersion,
            'secondStepVersion' => $secondStepVersion,
            'changePhone' => $mayChange ? ReviewWords::write("/admin/doctors/{$doctorId}/phone") : null,
            'resetSecondStep' => $mayReset ? ReviewWords::write("/admin/doctors/{$doctorId}/second-step/reset") : null,
        ];
    }
}
