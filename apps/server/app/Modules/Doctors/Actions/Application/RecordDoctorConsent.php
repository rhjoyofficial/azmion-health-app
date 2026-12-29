<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Application;

use App\Core\Audit\AuditContext;
use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorConsentRecord;
use App\Modules\Doctors\Support\DoctorConsentStatus;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Doctors\Support\OnboardingText;
use App\Modules\Doctors\Support\OwnDoctor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The evidence that a doctor agreed to the onboarding text (plan-WP-11 decision 9): who, which text, from which device
 * session, when. Written in two places only: while an application is sent, and on the consent page of a doctor after the
 * approval. Only the newest text counts, and only the one the page showed.
 */
final class RecordDoctorConsent
{
    public function __construct(
        private readonly OwnDoctor $own,
        private readonly OnboardingText $text,
        private readonly DoctorConsentStatus $status,
        private readonly AuditContext $context,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /**
     * The consent page of an approved or suspended doctor. Agreeing twice to one text writes one row.
     *
     * @throws DoctorProblem
     */
    public function handle(User $user, int $shownVersion): void
    {
        DB::transaction(function () use ($user, $shownVersion): void {
            $doctor = $this->own->lockPractising($user);
            Gate::forUser($user)->authorize('doctor_consent_give', $doctor);
            $documentId = $this->text->idOf($shownVersion, app()->getLocale());
            if (! $this->status->isCurrent($doctor->id)) {
                $this->write($doctor, $user, $documentId, $shownVersion);
            }
        }, 3);
    }

    /**
     * Inside the transaction that sends the application.
     *
     * @throws DoctorProblem
     */
    public function withApplication(Doctor $doctor, User $user, int $shownVersion): void
    {
        $this->write($doctor, $user, $this->text->idOf($shownVersion, app()->getLocale()), $shownVersion);
    }

    private function write(Doctor $doctor, User $user, string $documentId, int $version): void
    {
        $record = DoctorConsentRecord::query()->create([
            'doctor_id' => $doctor->id,
            'consent_document_id' => $documentId,
            'action' => 'given',
            'method' => 'in_app_tick',
            'device_session_id' => $this->context->deviceSessionId(),
            'given_by_user_id' => $user->id,
            'recorded_at' => $this->clock->now(),
        ]);
        $this->audit->audit('doctor_consent.recorded', $record, [], [
            'action' => 'given', 'doctor_id' => $doctor->id, 'consent_document_id' => $documentId, 'version' => $version,
        ]);
    }
}
