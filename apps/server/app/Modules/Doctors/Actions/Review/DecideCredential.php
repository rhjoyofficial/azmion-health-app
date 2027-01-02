<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Review;

use App\Core\Audit\AuditLogger;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\Scan\ScanState;
use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Doctors\Enums\CredentialStatus;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorCredential;
use App\Modules\Doctors\Models\DoctorCredentialFile;
use App\Modules\Doctors\Models\DoctorDocumentType;
use App\Modules\Doctors\Support\CredentialChoice;
use App\Modules\Doctors\Support\DoctorNotices;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Doctors\Support\NotSelfRule;
use App\Modules\Doctors\Support\RegistrationNumber;
use App\Modules\Doctors\Support\ReviewGuard;
use App\Modules\Doctors\Support\WorkAfterEnd;
use App\Modules\Foundation\Support\PermissionKeys;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * One document of a doctor who works here already: a renewal, or a kind that was asked for later (plan-WP-11 decision 16).
 * The document of an application is decided with the application (DecideApplication), through the same apply().
 *
 * The order of the statements is the rule. Only one registration may be verified at a time, and the database takes
 * bookability away the moment there is none: so the doctor row is taken first and what it said is remembered, the old
 * document steps down, the new one takes its place, and RecomputeBookability compares with what was remembered. Nobody
 * outside this transaction ever sees the moment in between, and no free time is lost on the way.
 *
 * A registration with another number than the doctor's is not accepted: the number is corrected first (CorrectBmdcNumber,
 * with its reason), then the document.
 *
 * Nobody can have read a file that the scanner has not found clean (plan-WP-25 decision 25), so a document with one is not accepted.
 *
 * @phpstan-import-type AfterEnd from WorkAfterEnd
 */
final class DecideCredential
{
    /** Of these a doctor has one accepted document at a time (doctor_credentials_one_verified_unique). */
    public const array ONE_AT_A_TIME = [DoctorDocumentType::BMDC_REGISTRATION, DoctorDocumentType::NID];

    public function __construct(
        private readonly Clock $clock,
        private readonly SettingsService $settings,
        private readonly ReviewGuard $guard,
        private readonly NotSelfRule $notSelf,
        private readonly RecomputeBookability $recompute,
        private readonly WorkAfterEnd $afterEnd,
        private readonly FileStore $files,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return AfterEnd what is left standing after the last day of the registration
     *
     * @throws DoctorProblem|StaleWrite
     */
    public function handle(User $reviewer, string $doctorId, string $credentialId, CredentialChoice $choice, ?string $version): array
    {
        $this->guard->check($reviewer, PermissionKeys::DOCTOR_CREDENTIALS_APPROVE);

        return DB::transaction(function () use ($reviewer, $doctorId, $credentialId, $choice, $version): array {
            // A real write, never a lock-only read: a second reviewer waits here at every isolation level.
            $was = DB::selectOne('UPDATE doctors SET updated_at = updated_at WHERE id = ?::uuid RETURNING is_bookable, credentials_valid_until', [$doctorId]);
            $doctor = Doctor::query()->whereNull('erased_at')->findOrFail($doctorId);
            $credential = DoctorCredential::query()->where('doctor_id', $doctorId)->findOrFail($credentialId);
            $this->guard->stillHolds($reviewer, PermissionKeys::DOCTOR_CREDENTIALS_APPROVE);
            $this->notSelf->assertNotSelf($reviewer, $doctorId);
            ETag::check('doctor_credentials', $credential->id, $version);
            if (! in_array($doctor->status, [DoctorStatus::Approved->value, DoctorStatus::Suspended->value], true)) {
                throw new DoctorProblem('doctor_not_approved', 409, namespace: 'doctors_admin');
            }

            if ($choice->isVerified && $credential->type === DoctorDocumentType::BMDC_REGISTRATION) {
                RegistrationNumber::assertSame($doctor, [$credential->id], 'renewal_number_differs');
            }

            $this->apply($doctor, $credential->id, $choice, $reviewer);
            $changes = $this->recompute->handle($doctorId, (bool) $was->is_bookable);
            ScheduleClash::tellAfterEnd($doctorId, $was->credentials_valid_until, $changes);
            ETag::touch('doctor_credentials', $credential->id);
            DoctorNotices::sendAfterCommit($doctor->user_id,
                $choice->isVerified ? 'doctor.credential_renewal_verified' : 'doctor.credential_renewal_rejected');

            return $this->afterEnd->of($doctorId);
        }, 3);
    }

    /**
     * Can these choices be written as they are? Asked before a first approval is kept: the dates are used days later, when the
     * second person approves, and the refusal would then meet the wrong one (review of W11-B, L3 and L5).
     *
     * @param  array<string, CredentialChoice>  $choices  credential id => choice
     *
     * @throws DoctorProblem
     */
    public function assertPossible(Doctor $doctor, array $choices): void
    {
        $credentials = DoctorCredential::query()->with('documentType')->where('doctor_id', $doctor->id)->whereKey(array_keys($choices))->orderBy('id')->get()->keyBy('id');
        $taken = [];
        foreach ($choices as $credentialId => $choice) {
            $credential = $this->waiting($credentials->get($credentialId) ?? throw new ModelNotFoundException);
            if (! $choice->isVerified) {
                continue;
            }
            $this->assertFilesClean($credential);
            $this->dates($credential, $choice);
            if (in_array($credential->type, self::ONE_AT_A_TIME, true) && in_array($credential->type, $taken, true)) {
                throw self::refused($credential, 'one_document_only');
            }
            $taken[] = $credential->type;
        }
    }

    /** @throws DoctorProblem 422 `credential_file_waits` or `credential_file_stopped` */
    private function assertFilesClean(DoctorCredential $credential): void
    {
        $ids = DoctorCredentialFile::query()->where('credential_id', $credential->id)->pluck('file_id')->push($credential->file_id)->filter()->unique();
        $states = StoredFile::query()->whereKey($ids)->orderBy('id')->get()->map(fn (StoredFile $file): ScanState => $this->files->stateOf($file));
        if ($states->contains(fn (ScanState $state): bool => $state->isStopped())) {
            throw self::refused($credential, 'credential_file_stopped');
        }
        if ($states->contains(fn (ScanState $state): bool => ! $state->mayLeave())) {
            throw self::refused($credential, 'credential_file_waits');
        }
    }

    /** @throws DoctorProblem 409 */
    private function waiting(DoctorCredential $credential): DoctorCredential
    {
        return $credential->status === CredentialStatus::Pending->value
            ? $credential
            : throw new DoctorProblem('credential_already_decided', 409, namespace: 'doctors_admin');
    }

    /**
     * Writes one choice. The caller holds the doctor row and recomputes the bookability after its last choice.
     *
     * @throws DoctorProblem 409 `credential_already_decided`, 422 for dates that cannot stand and files that are not clean
     */
    public function apply(Doctor $doctor, string $credentialId, CredentialChoice $choice, User $reviewer): DoctorCredential
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('DecideCredential::apply() must run inside the transaction that holds the doctor row.');
        }
        $credential = $this->waiting(DoctorCredential::query()->where('doctor_id', $doctor->id)->findOrFail($credentialId));
        $before = ['status' => $credential->status, 'issued_on' => $credential->issued_on, 'expires_on' => $credential->expires_on];

        if ($choice->isVerified) {
            $this->assertFilesClean($credential);
            [$issuedOn, $expiresOn] = $this->dates($credential, $choice);
            $this->stepDown($credential, $reviewer);
            $credential->fill([
                'status' => CredentialStatus::Verified->value, 'issued_on' => $issuedOn, 'expires_on' => $expiresOn,
                'verified_by' => $reviewer->id, 'verified_at' => $this->clock->now(), 'check_note' => $choice->text, 'warned_at' => null,
            ])->save();
        } else {
            $credential->fill(['status' => CredentialStatus::Rejected->value, 'check_note' => $choice->text])->save();
        }
        $this->audit->audit('doctor_credential.decided', $credential, $before, [
            'status' => $credential->status, 'issued_on' => $credential->issued_on, 'expires_on' => $credential->expires_on,
            'number_masked' => $credential->maskedNumber(), 'check_note' => $credential->check_note,
        ]);

        return $credential;
    }

    /** The accepted document this one takes the place of: the one it renews, and any other where only one may stand. */
    private function stepDown(DoctorCredential $new, User $reviewer): void
    {
        $old = DoctorCredential::query()->where('doctor_id', $new->doctor_id)->where('status', CredentialStatus::Verified->value)
            ->where('type', $new->type)->whereKeyNot($new->id)
            ->when(! in_array($new->type, self::ONE_AT_A_TIME, true), fn ($query) => $query->whereKey($new->replaces_id))
            ->orderBy('id')->get();
        foreach ($old as $credential) {
            $credential->update(['status' => CredentialStatus::Superseded->value]);
            $this->audit->audit('doctor_credential.decided', $credential, ['status' => CredentialStatus::Verified->value],
                ['status' => CredentialStatus::Superseded->value]);
        }
    }

    private static function day(mixed $given): ?string
    {
        return $given instanceof CarbonInterface ? $given->format('Y-m-d') : null;
    }

    /**
     * The dates as typed, else as the doctor gave them. A kind of document that ends is accepted only with an end that is
     * still to come: one that ended yesterday would be taken away again the same night.
     *
     * @return array{string|null, string|null}
     */
    private function dates(DoctorCredential $credential, CredentialChoice $choice): array
    {
        $issuedOn = $choice->issuedOn ?? self::day($credential->getAttribute('issued_on'));
        $expiresOn = $choice->expiresOn ?? self::day($credential->getAttribute('expires_on'));
        $today = DhakaTime::date($this->clock->now());

        $this->assertDays($credential, $issuedOn, $expiresOn, $today);
        $ends = $credential->type === DoctorDocumentType::BMDC_REGISTRATION || (bool) $credential->documentType?->has_expiry;
        if ($ends && $expiresOn === null) {
            throw self::refused($credential, 'credential_end_missing');
        }
        if ($expiresOn !== null && ($expiresOn <= $today || ($issuedOn !== null && $expiresOn < $issuedOn))) {
            throw self::refused($credential, 'credential_ended');
        }

        return [$issuedOn, $expiresOn];
    }

    /**
     * The dates of an accepted document as they are corrected afterwards (CorrectCredentialDates, the only caller): the same
     * limits, but the end may be over, because that is what was typed wrong.
     *
     * @return array{string|null, string|null}
     *
     * @throws DoctorProblem 422
     */
    public function correctedDates(DoctorCredential $credential, ?string $issuedOn, ?string $expiresOn): array
    {
        $issuedOn ??= self::day($credential->getAttribute('issued_on'));
        $expiresOn ??= self::day($credential->getAttribute('expires_on'));
        $this->assertDays($credential, $issuedOn, $expiresOn, DhakaTime::date($this->clock->now()));
        if ($issuedOn !== null && $expiresOn !== null && $expiresOn < $issuedOn) {
            throw self::refused($credential, 'credential_issued_later');
        }

        return [$issuedOn, $expiresOn];
    }

    /**
     * Real days, not issued in the future, and no end further away than a document can be valid (H2): the year 2072 typed for
     * 2027 would keep somebody at work for 45 years.
     *
     * @throws DoctorProblem 422
     */
    private function assertDays(DoctorCredential $credential, ?string $issuedOn, ?string $expiresOn, string $today): void
    {
        foreach ([$issuedOn, $expiresOn] as $day) {
            if ($day !== null && ! self::isDay($day)) {
                throw self::refused($credential, 'credential_date_wrong');
            }
        }
        if ($issuedOn !== null && $issuedOn > $today) {
            throw self::refused($credential, 'credential_issued_later');
        }
        $latest = CarbonImmutable::parse($today, 'UTC')->addYearsNoOverflow($this->settings->int('doctors.document_max_valid_years'))->format('Y-m-d');
        if ($expiresOn !== null && $expiresOn > $latest) {
            throw self::refused($credential, 'credential_too_long');
        }
    }

    private static function refused(DoctorCredential $credential, string $code): DoctorProblem
    {
        return new DoctorProblem($code, 422, 'credentials', 'doctors_admin', ['type' => $credential->type]);
    }

    private static function isDay(string $day): bool
    {
        return preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $day, $part) === 1 && checkdate((int) $part[2], (int) $part[3], (int) $part[1]);
    }
}
