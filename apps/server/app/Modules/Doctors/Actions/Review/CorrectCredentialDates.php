<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Review;

use App\Core\Audit\AuditLogger;
use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Doctors\Enums\CredentialStatus;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorCredential;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Doctors\Support\NotSelfRule;
use App\Modules\Doctors\Support\ReviewGuard;
use App\Modules\Doctors\Support\WorkAfterEnd;
use App\Modules\Foundation\Support\PermissionKeys;
use Illuminate\Support\Facades\DB;

/**
 * A date of an accepted document that a reviewer typed wrong (review of W11-B, H2). A last day too far away keeps somebody at
 * work after the licence is over, one too near takes work away: so it asks for what the acceptance asked for, and a reason.
 *
 * A day that is over is a true correction, not a mistake: the document then ends in this same transaction, the way the night
 * job ends it, and the doctor stops working. An ended document is not brought back here; that takes a new one.
 *
 * @phpstan-import-type AfterEnd from WorkAfterEnd
 */
final class CorrectCredentialDates
{
    public function __construct(
        private readonly Clock $clock,
        private readonly ReviewGuard $guard,
        private readonly NotSelfRule $notSelf,
        private readonly DecideCredential $credentials,
        private readonly RecomputeBookability $recompute,
        private readonly ExpireCredentials $expire,
        private readonly WorkAfterEnd $afterEnd,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  string|null  $issuedOn  null: as it stands
     * @param  string|null  $expiresOn  null: as it stands
     * @return AfterEnd what is left standing after the last day
     *
     * @throws DoctorProblem|StaleWrite
     */
    public function handle(User $actor, string $doctorId, string $credentialId, ?string $issuedOn, ?string $expiresOn, string $reason, ?string $version): array
    {
        $this->guard->check($actor, PermissionKeys::DOCTOR_CREDENTIALS_APPROVE);
        $reason = ReviewGuard::reason($reason);

        return DB::transaction(function () use ($actor, $doctorId, $credentialId, $issuedOn, $expiresOn, $reason, $version): array {
            // The lock of every writer of a document: a real write on the doctor row, and what it said before.
            $was = DB::selectOne('UPDATE doctors SET updated_at = updated_at WHERE id = ?::uuid RETURNING is_bookable, credentials_valid_until', [$doctorId]);
            $doctor = Doctor::query()->whereNull('erased_at')->findOrFail($doctorId);
            $credential = DoctorCredential::query()->where('doctor_id', $doctorId)->findOrFail($credentialId);
            $this->guard->stillHolds($actor, PermissionKeys::DOCTOR_CREDENTIALS_APPROVE);
            $this->notSelf->assertNotSelf($actor, $doctorId);
            ETag::check('doctor_credentials', $credential->id, $version);
            if (! in_array($doctor->status, [DoctorStatus::Approved->value, DoctorStatus::Suspended->value], true)) {
                throw new DoctorProblem('doctor_not_approved', 409, namespace: 'doctors_admin');
            }
            $credential->refresh();
            if ($credential->status !== CredentialStatus::Verified->value) {
                throw new DoctorProblem('credential_not_accepted', 409, namespace: 'doctors_admin');
            }

            $before = ['issued_on' => $credential->getRawOriginal('issued_on'), 'expires_on' => $credential->getRawOriginal('expires_on')];
            [$issued, $ends] = $this->credentials->correctedDates($credential, $issuedOn, $expiresOn);
            $after = ['issued_on' => $issued, 'expires_on' => $ends];
            if ($after !== $before) {
                // The reminder was for the other day.
                $credential->update([...$after, 'warned_at' => null]);
                $this->audit->audit('doctor_credential.dates_corrected', $credential, $before, $after, $reason);
                if ($ends !== null && $ends < DhakaTime::date($this->clock->now())) {
                    $this->expire->handle($doctorId);
                } else {
                    $changes = $this->recompute->handle($doctorId, (bool) $was->is_bookable);
                    ScheduleClash::tellAfterEnd($doctorId, $was->credentials_valid_until, $changes);
                }
                ETag::touch('doctor_credentials', $credential->id);
            }

            return $this->afterEnd->of($doctorId);
        }, 3);
    }
}
