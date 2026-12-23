<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Review;

use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Events\DoctorApproved;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Support\CredentialChoice;
use App\Modules\Doctors\Support\DoctorNotices;
use App\Modules\Doctors\Support\RegistrationNumber;
use App\Modules\Foundation\Actions\GrantRole;
use App\Modules\Foundation\Models\UserRole;
use App\Modules\Foundation\Support\SecurityNotices;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * What an approval does (plan-WP-11 decision 22): the documents, the status, the role DOC, the calendar and the
 * bookability, all in the transaction of DecideApplication, which is the only caller. That one has asked every question
 * before (the key, the fresh confirmation, never oneself, the checklist, the documents, the consent, the second approver)
 * and holds the `users` row and then the `doctors` row, in this order, because GrantRole takes the `users` row again.
 *
 * Every approval is told to all admins: with one reviewer that notice is what makes a wrong approval visible.
 */
final class ApproveDoctor
{
    public const string ROLE = 'DOC';

    public function __construct(
        private readonly Clock $clock,
        private readonly DecideCredential $credentials,
        private readonly GrantRole $grant,
        private readonly RecomputeBookability $recompute,
    ) {}

    /** @param  array<string, CredentialChoice>  $choices  credential id => what the reviewer chose */
    public function handle(Doctor $doctor, User $reviewer, array $choices): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('ApproveDoctor must run inside the transaction of DecideApplication.');
        }
        foreach ($choices as $credentialId => $choice) {
            $this->credentials->apply($doctor, $credentialId, $choice, $reviewer);
        }

        // The trigger of the credentials wrote the end date into the row meanwhile.
        $doctor->refresh();
        RegistrationNumber::assertSame($doctor);
        $doctor->fill(['approved_at' => $this->clock->now(), 'approved_by' => $reviewer->id]);
        $doctor->transitionTo(DoctorStatus::Approved, null, $reviewer);

        $holdsRole = UserRole::query()->where('user_id', $doctor->user_id)->whereNull('revoked_at')
            ->whereHas('role', fn ($role) => $role->where('code', self::ROLE))->exists();
        if (! $holdsRole) {
            $this->grant->handle($doctor->user()->sole(), self::ROLE, $reviewer);
        }
        $this->recompute->handle($doctor->id, false);

        DoctorNotices::sendAfterCommit($doctor->user_id, 'doctor.application_approved');
        SecurityNotices::sendToAdminsAfterCommit('security.doctor_approved');
        event(new DoctorApproved($doctor->id, $reviewer->id));
    }
}
