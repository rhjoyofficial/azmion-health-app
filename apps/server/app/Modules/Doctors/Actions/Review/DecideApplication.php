<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Review;

use App\Core\Audit\AuditLogger;
use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Doctors\Enums\CredentialStatus;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Events\DoctorStatusChanged;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorApprovalReview;
use App\Modules\Doctors\Models\DoctorCredential;
use App\Modules\Doctors\Support\ApprovalChecklist;
use App\Modules\Doctors\Support\CredentialChoice;
use App\Modules\Doctors\Support\DoctorConsentStatus;
use App\Modules\Doctors\Support\DoctorNotices;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Doctors\Support\NotSelfRule;
use App\Modules\Doctors\Support\RegistrationNumber;
use App\Modules\Doctors\Support\RequiredDocuments;
use App\Modules\Doctors\Support\ReviewGuard;
use App\Modules\Foundation\Support\PermissionKeys;
use App\Modules\Foundation\Support\SecondStepLock;
use App\Modules\Payments\Actions\Fees\CloseOpenOffer;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The decision about an application: approve, reject, or ask for more (plan-WP-11 decisions 20 to 22). An approval lets a
 * person treat patients, so everything is asked again here, under the locks, from the database: the key and a fresh
 * confirmation, never oneself, the page's version, every item of the checklist, every document the admin's list asks for,
 * the claimed BMDC number on the registration, a primary speciality that is in use, and the onboarding consent in its
 * newest version.
 *
 * One decision wins. Two reviewers meet on the `users` row and then on the `doctors` row; the second one's version is old
 * and the answer is `stale_write`.
 *
 * With `doctors.approval.second_approver` on, the first approval is only written down: the row keeps the dates that were
 * typed, the status stays `under_review`, and the approval happens when ANOTHER person approves too. What the second one
 * types wins; what that person leaves out is taken from the first. Approvals before the newest submission do not count.
 *
 * @phpstan-type StoredChecklist array{items: list<array{key: string, text: string, is_ticked: bool}>, credentials: array<string, array<string, string|null>>}
 */
final class DecideApplication
{
    public const string APPROVE = 'approve';

    public const string REJECT = 'reject';

    public const string REQUEST_CHANGES = 'request_changes';

    /** @var list<string> */
    public const array DECISIONS = [self::APPROVE, self::REJECT, self::REQUEST_CHANGES];

    /** The statuses in which an application can be decided. */
    public const array OPEN = [DoctorStatus::Applied->value, DoctorStatus::UnderReview->value];

    public function __construct(
        private readonly Clock $clock,
        private readonly SettingsService $settings,
        private readonly ReviewGuard $guard,
        private readonly NotSelfRule $notSelf,
        private readonly SecondStepLock $lock,
        private readonly ApprovalChecklist $checklist,
        private readonly RequiredDocuments $documents,
        private readonly DoctorConsentStatus $consent,
        private readonly DecideCredential $credentials,
        private readonly ApproveDoctor $approve,
        private readonly RecomputeBookability $recompute,
        private readonly CloseOpenOffer $closeOffer,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  list<string>  $ticks  the keys of the ticked items
     * @param  array<string, CredentialChoice>  $choices  credential id => choice; a document left out stays as it is
     * @return string the status after it; `under_review` for a first approval that waits for the second
     *
     * @throws DoctorProblem|StaleWrite
     */
    public function handle(User $reviewer, string $doctorId, string $decision, array $ticks, array $choices, ?string $reason, ?string $version): string
    {
        $this->guard->check($reviewer, PermissionKeys::DOCTOR_APPLICATIONS_DECIDE);
        $reason = $decision === self::APPROVE ? null : ReviewGuard::reason($reason);

        try {
            return DB::transaction(function () use ($reviewer, $doctorId, $decision, $ticks, $choices, $reason, $version): string {
                $doctor = $this->take($reviewer, $doctorId, $version);
                $from = $doctor->status;
                $items = $this->checklist->ticked($ticks);
                if ($decision === self::APPROVE) {
                    $this->approve($reviewer, $doctor, $items, $choices);
                } else {
                    $this->close($reviewer, $doctor, $decision, $items, $choices, (string) $reason);
                }
                $this->audit->audit('doctor.application_decided', $doctor, ['status' => $from], ['status' => $doctor->status, 'decision' => $decision], $reason);
                ETag::touch('doctors', $doctorId);
                if ($doctor->status !== $from) {
                    event(new DoctorStatusChanged($doctorId, $from, $doctor->status));
                }

                return $doctor->status;
            }, 3);
        } catch (UniqueConstraintViolationException $e) {
            // Another working doctor has this number: two people, or one person twice. Nothing of the approval is kept.
            throw str_contains($e->getMessage(), 'doctors_bmdc_number_key_unique')
                ? new DoctorProblem('bmdc_number_in_use', 409, namespace: 'doctors_admin')
                : $e;
        }
    }

    /** The locks in the order of decision 31, and then every question about who asks and what is still open. */
    private function take(User $reviewer, string $doctorId, ?string $version): Doctor
    {
        $userId = DB::table('doctors')->where('id', $doctorId)->value('user_id') ?? throw new ModelNotFoundException;
        $this->lock->lockUser($userId);
        ETag::check('doctors', $doctorId, $version);
        // An application that was never sent is no application of a reviewer (R9, H2).
        $doctor = Doctor::query()->whereNull('erased_at')->where('status', '<>', DoctorStatus::Draft->value)->findOrFail($doctorId);
        $this->notSelf->assertNotSelf($reviewer, $doctorId);
        if (! in_array($doctor->status, self::OPEN, true)) {
            throw new DoctorProblem('application_already_decided', 409, namespace: 'doctors_admin');
        }

        return $doctor;
    }

    /**
     * @param  list<array{key: string, text: string, is_ticked: bool}>  $items
     * @param  array<string, CredentialChoice>  $choices
     */
    private function approve(User $reviewer, Doctor $doctor, array $items, array $choices): void
    {
        $needsTwo = $this->settings->fresh('doctors.approval.second_approver') === true;
        $earlier = $needsTwo ? $this->earlierApprovals($doctor->id) : [];
        if (in_array($reviewer->id, array_column($earlier, 'reviewer_id'), true)) {
            throw new DoctorProblem('second_approver_must_differ', 409, namespace: 'doctors_admin');
        }
        $choices = [...$this->choicesOf($earlier, $doctor->id), ...$choices];
        $this->assertComplete($doctor, $items, $choices);
        $this->write($reviewer, $doctor, self::APPROVE, null, $items, $choices);

        if ($needsTwo && $earlier === []) {
            if ($doctor->status === DoctorStatus::Applied->value) {
                $doctor->transitionTo(DoctorStatus::UnderReview, null, $reviewer);
            }

            return;
        }
        $this->approve->handle($doctor, $reviewer, $choices);
    }

    /**
     * Reject, or ask for more. What was judged on the way is kept: an accepted document counts in the next round, and the
     * doctor reads why another one was refused.
     *
     * @param  list<array{key: string, text: string, is_ticked: bool}>  $items
     * @param  array<string, CredentialChoice>  $choices
     */
    private function close(User $reviewer, Doctor $doctor, string $decision, array $items, array $choices, string $reason): void
    {
        $this->write($reviewer, $doctor, $decision, $reason, $items, $choices);
        foreach ($choices as $credentialId => $choice) {
            $this->credentials->apply($doctor, $credentialId, $choice, $reviewer);
        }
        $doctor->refresh();
        $rejected = $decision === self::REJECT;
        $doctor->transitionTo($rejected ? DoctorStatus::Rejected : DoctorStatus::ChangesRequested, $reason, $reviewer);
        if ($rejected) {
            $this->closeOffer->handle($doctor->id, $reviewer);
        }
        $this->recompute->handle($doctor->id, false);
        DoctorNotices::sendAfterCommit($doctor->user_id, $rejected ? 'doctor.application_rejected' : 'doctor.application_changes_requested');
    }

    /**
     * @param  list<array{key: string, text: string, is_ticked: bool}>  $items
     * @param  array<string, CredentialChoice>  $choices
     *
     * @throws DoctorProblem 422, each naming what is missing
     */
    private function assertComplete(Doctor $doctor, array $items, array $choices): void
    {
        $doctorId = $doctor->id;
        $refuse = fn (string $code, string $field, array $facts = []) => throw new DoctorProblem($code, 422, $field, 'doctors_admin', $facts);

        $open = array_values(array_filter($items, fn (array $item): bool => ! $item['is_ticked']));
        if ($open !== [] || $items === []) {
            $refuse('checklist_not_complete', 'checklist', ['missing' => array_column($open, 'key')]);
        }
        $verifying = array_keys(array_filter($choices, fn (CredentialChoice $choice): bool => $choice->isVerified));
        $types = DoctorCredential::query()->where('doctor_id', $doctorId)->whereKey($verifying)->pluck('type')->all();
        $missing = $this->documents->missingForApproval($doctorId, array_values(array_unique($types)));
        if ($missing->isNotEmpty()) {
            $refuse('documents_missing', 'credentials', ['missing' => $missing->pluck('code')->all()]);
        }
        // Asked here for the first of two approvals too; ApproveDoctor asks it once more of what then stands.
        RegistrationNumber::assertSame($doctor, $verifying);
        $hasPrimary = DB::table('doctor_specialities as l')->join('specialities as s', 's.id', '=', 'l.speciality_id')
            ->where('l.doctor_id', $doctorId)->where('l.is_primary', true)->where('s.is_active', true)->exists();
        if (! $hasPrimary) {
            $refuse('primary_speciality_missing', 'form');
        }
        if (! $this->consent->isCurrent($doctorId)) {
            $refuse('doctor_consent_required', 'form');
        }
    }

    /**
     * The approvals of this round: since the newest submission, compared in SQL with microseconds.
     *
     * @return list<DoctorApprovalReview> oldest first
     */
    private function earlierApprovals(string $doctorId): array
    {
        return array_values(DoctorApprovalReview::query()->where('doctor_id', $doctorId)->where('decision', self::APPROVE)
            ->whereRaw('decided_at >= (SELECT d.submitted_at FROM doctors d WHERE d.id = doctor_approval_reviews.doctor_id)')
            ->orderBy('decided_at')->orderBy('id')->get()->all());
    }

    /**
     * What the first approver chose, for the documents that still wait: one that was decided meanwhile stands as it is.
     *
     * @param  list<DoctorApprovalReview>  $reviews
     * @return array<string, CredentialChoice>
     */
    private function choicesOf(array $reviews, string $doctorId): array
    {
        $stored = [];
        foreach ($reviews as $review) {
            $stored = [...$stored, ...(array) data_get($review->checklist, 'credentials', [])];
        }
        $waiting = DoctorCredential::query()->where('doctor_id', $doctorId)->where('status', CredentialStatus::Pending->value)
            ->whereKey(array_keys($stored))->pluck('id')->all();

        return array_map(CredentialChoice::from(...), array_intersect_key($stored, array_flip($waiting)));
    }

    /**
     * @param  list<array{key: string, text: string, is_ticked: bool}>  $items
     * @param  array<string, CredentialChoice>  $choices
     */
    private function write(User $reviewer, Doctor $doctor, string $decision, ?string $reason, array $items, array $choices): void
    {
        DoctorApprovalReview::query()->create([
            'doctor_id' => $doctor->id, 'reviewer_id' => $reviewer->id, 'decision' => $decision, 'reason' => $reason,
            'checklist' => ['items' => $items, 'credentials' => array_map(fn (CredentialChoice $choice): array => $choice->toArray(), $choices)],
            'decided_at' => $this->clock->now(),
        ]);
    }
}
