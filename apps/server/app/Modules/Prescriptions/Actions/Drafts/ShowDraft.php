<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Actions\Drafts;

use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Calls\Support\ConsultStates;
use App\Modules\Prescriptions\Checks\CheckPrescription;
use App\Modules\Prescriptions\Contracts\CallFacts;
use App\Modules\Prescriptions\Enums\DoseUnit;
use App\Modules\Prescriptions\Enums\ScheduleKind;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Support\DraftJson;
use App\Modules\Prescriptions\Support\PatientBox;
use App\Modules\Prescriptions\Support\RxAccess;
use App\Modules\Prescriptions\Support\SafetyFacts;
use App\Modules\Prescriptions\Support\SavedDraft;
use App\Modules\Prescriptions\Support\SigningReady;
use App\Modules\Prescriptions\Support\WarningRows;
use App\Modules\Prescriptions\Support\WritingRules;

/** Everything the writing page of one consult shows (plan-WP-17, routes): the draft with its warnings, the patient, and why it cannot be written. */
final class ShowDraft
{
    public function __construct(
        private readonly RxAccess $access,
        private readonly WritingRules $rules,
        private readonly CheckPrescription $checker,
        private readonly WarningRows $warnings,
        private readonly PatientBox $patients,
        private readonly CallFacts $calls,
        private readonly SigningReady $ready,
        private readonly ConsultStates $consults,
        private readonly SettingsService $settings,
    ) {}

    /** @return array<string, mixed> RxWritingPage, with its line in the access log */
    public function handle(User $doctor, string $consultId, string $locale): array
    {
        $this->consults->wasRead($this->access->ownConsult($doctor, $consultId)->id);

        return $this->read($doctor, $consultId, $locale);
    }

    /** @return array<string, mixed> the same for a page that has written its line in the access log (the workspace, plan-WP-19 decision 4) */
    public function read(User $doctor, string $consultId, string $locale): array
    {
        $consult = $this->access->ownConsult($doctor, $consultId);
        $living = $this->rules->living($consult->id);
        $draft = $living === null ? null : $this->rules->draftOf($living);
        $saved = $living === null || $draft === null ? null
            : new SavedDraft($living, $draft, $consult, $this->checker->check($draft, $living, $consult), $this->warnings->answers($draft));
        $last = Prescription::query()->with('currentVersion')->where('consult_id', $consult->id)->orderByDesc('created_at')->orderByDesc('id')->first();
        $facts = SafetyFacts::fromJson($draft?->safety_facts_enc);

        return [
            'consult' => [
                'id' => $consult->id, 'status' => $consult->status, 'mode' => $consult->mode, 'label' => $consult->label, 'outcome' => $consult->serviceOutcome,
                'videoSeconds' => $this->calls->videoSeconds($consult->id), 'endedAt' => $consult->endedAt?->toIso8601ZuluString(),
                'closedAt' => $consult->closedAt?->toIso8601ZuluString(), 'closeKind' => $consult->closeKind,
                'openPoints' => $consult->status === 'closed' ? [] : $this->calls->openPoints($consult->id),
            ],
            'patient' => $this->patients->of($doctor, $consult->personId, $living?->id, $facts, $locale),
            'draft' => $saved === null ? null : DraftJson::of($saved, $locale),
            'refusal' => $this->rules->refusal($consult, $living),
            'signed' => self::signed($last),
            'missingForSigning' => $this->ready->missing(),
            'officePhone' => $this->settings->string('brand.support_phone'),
            'reasonMinChars' => $this->settings->int('rx.amend_reason_min_chars'),
            'choices' => ['units' => array_column(DoseUnit::cases(), 'value'), 'kinds' => array_column(ScheduleKind::cases(), 'value')],
        ];
    }

    /** @return array<string, mixed>|null the version that counts, or the cancelled one */
    public static function signed(?Prescription $prescription): ?array
    {
        $version = $prescription?->currentVersion;

        return $prescription === null || $version?->signed_at === null ? null : [
            'prescriptionId' => $prescription->id, 'number' => $prescription->number, 'version' => $version->version_no, 'status' => $prescription->status,
            'signedAt' => $version->signed_at->toIso8601ZuluString(), 'cancelledAt' => $version->cancelled_at?->toIso8601ZuluString(),
        ];
    }
}
