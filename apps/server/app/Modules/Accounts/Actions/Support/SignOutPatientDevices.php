<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Support;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\SentInvitations;
use App\Models\User;
use App\Modules\Foundation\Actions\ConsumeTicket;
use App\Modules\Foundation\Actions\VerifyCode;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\DeviceSessionRevoker;
use App\Modules\Foundation\Support\SecondStepLock;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Operations sign a patient out of every device (plan-WP-08 decision 36, AD-09), with a written reason.
 *
 * Who may call: the route carries `accounts.patient_lookup`. Patient accounts only: any other account kind is not found
 * here, so an operations user can never sign out a staff member, a doctor or a partner from this page (WP-07 R16).
 * Under the account's row lock (the lock order of ConfirmPhoneChange: the users row, the tickets, the device rows) every
 * open ticket of the account is spent, as by a staff lock (LockAccount::lockNow): a forgot-PIN or sign-in ticket won before
 * the sign-out must not give a new session after it. So is every code still open that was sent to the number: whoever read
 * one before the sign-out would be back in at once (review RW8D2, L-4), and so ends every invitation the account has sent. Then every live device session is revoked with its app tokens and its
 * trust, and one audit row `account.signed_out_all` holds the reason and the count. The account stays as it was: this is
 * not a lock.
 */
final class SignOutPatientDevices
{
    public const string ACTION = 'account.signed_out_all';

    public function __construct(
        private readonly SecondStepLock $lock,
        private readonly ConsumeTicket $tickets,
        private readonly VerifyCode $codes,
        private readonly SentInvitations $invitations,
        private readonly DeviceSessionRevoker $revoker,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return int how many devices were signed out
     *
     * @throws ModelNotFoundException when $patientId is not a patient account
     */
    public function handle(User $actor, string $patientId, string $reason): int
    {
        return DB::transaction(function () use ($actor, $patientId, $reason): int {
            $patient = User::query()->where('account_kind', 'patient')->findOrFail($patientId);
            $this->lock->lockUser($patient->id);
            $this->tickets->voidAll($patient->id);
            // The number as it is now, under the lock: a move may have finished while this waited.
            $this->codes->voidAll((string) $patient->refresh()->phone_hash, Surface::PatientWeb->audience());
            $this->invitations->endAll($patient->id, SentInvitations::SIGNED_OUT_EVERYWHERE);
            $revoked = $this->revoker->revokeAll($patient->id, null, $actor->id);
            $this->audit->audit(self::ACTION, $patient, after: ['devices_signed_out_count' => count($revoked)], reason: $reason);

            return count($revoked);
        }, 2);
    }
}
