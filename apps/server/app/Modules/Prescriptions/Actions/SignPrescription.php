<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\StillSignedIn;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Doctors\Support\ApprovedDoctor;
use App\Modules\Prescriptions\Contracts\CallFacts;
use App\Modules\Prescriptions\Events\PrescriptionReplaced;
use App\Modules\Prescriptions\Events\PrescriptionSigned;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Prescriptions\Support\ConsultClosing;
use App\Modules\Prescriptions\Support\HiddenConflicts;
use App\Modules\Prescriptions\Support\MaySignNow;
use App\Modules\Prescriptions\Support\PatientRows;
use App\Modules\Prescriptions\Support\Prepared;
use App\Modules\Prescriptions\Support\PrepareWords;
use App\Modules\Prescriptions\Support\RxLocks;
use App\Modules\Prescriptions\Support\RxProblem;
use App\Modules\Prescriptions\Support\Signed;
use App\Modules\Prescriptions\Support\WarningRows;
use App\Modules\Prescriptions\Support\WordsSeal;
use App\Modules\Prescriptions\Support\WritingRules;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The signature (plan-WP-17 decisions 20 to 25): one transaction in one order. Who signs is asked before anything is built; what is signed
 * is what the preview showed, or 409; the check runs again and only this run counts; the database looks once more.
 */
final class SignPrescription
{
    /** A trigger that says no: something changed in the second between our look and the write. */
    private const string REFUSED_BY_THE_GUARD = '23514';

    public function __construct(
        private readonly RxLocks $locks,
        private readonly StillSignedIn $signedIn,
        private readonly WritingRules $rules,
        private readonly MaySignNow $may,
        private readonly PrepareWords $prepare,
        private readonly WordsSeal $seal,
        private readonly CallFacts $calls,
        private readonly ConsultClosing $closing,
        private readonly HiddenConflicts $hidden,
        private readonly PatientRows $patient,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  string  $wordsHash  of the preview the doctor saw
     * @param  string|null  $closeReason  when a point of the checklist is open
     *
     * @throws RxProblem
     */
    public function handle(User $doctor, string $prescriptionId, string $wordsHash, ?string $closeReason = null): Signed
    {
        $row = Prescription::query()->whereKey($prescriptionId)->where('doctor_id', ApprovedDoctor::idOf($doctor))->first() ?? throw new NotFoundHttpException;
        try {
            return DB::transaction(fn (): Signed => $this->sign($doctor, $row, $wordsHash, $closeReason), 3);
        } catch (QueryException $refused) {
            if ($refused->getCode() !== self::REFUSED_BY_THE_GUARD) {
                throw $refused;
            }
            // Its words may name a medicine: only the id goes into the log.
            Log::warning('the database refused a signature', ['prescription_id' => $prescriptionId]);
            throw new RxProblem('changed_since_preview');
        }
    }

    private function sign(User $doctor, Prescription $row, string $wordsHash, ?string $closeReason): Signed
    {
        $this->locks->person($row->person_id);
        $this->signedIn->assert($doctor->id);
        $consult = $this->locks->consult($row->consult_id);
        $prescription = $this->locks->prescription($row->id);

        $draft = $this->rules->draftOf($prescription);
        if ($draft === null) {
            return $this->thereAlready($prescription, $wordsHash);
        }
        if ($consult->status !== 'ended' && $consult->status !== 'closed') {
            throw new RxProblem('call_running');
        }
        $this->rules->assertMayWrite($consult, $prescription);
        $device = $this->may->assert($prescription->doctor_id);

        $ready = $this->prepare->of($prescription, $draft, $consult);
        $this->assertComplete($ready, $draft);
        if (! hash_equals($ready->wordsHash, $wordsHash)) {
            throw new RxProblem('changed_since_preview');
        }

        $now = $this->clock->now();
        $patientHash = hash('sha256', $ready->patientBytes, true);
        $recordHash = hash('sha256', $ready->recordBytes, true);
        $seal = $this->seal->make($draft->id, $patientHash, $recordHash);
        $old = $prescription->status === 'draft' ? null : PrescriptionVersion::query()->findOrFail((string) $prescription->current_version_id);
        $old?->update(['status' => 'superseded']);
        $draft->update([
            'status' => 'signed', 'signed_at' => $now, 'signed_by_doctor_id' => $prescription->doctor_id, 'signed_device_session_id' => $device,
            'signature_method' => 'session', 'rule_set_id' => $ready->result->ruleSetId, 'mode_at_sign' => $consult->mode,
            'video_seconds_at_sign' => $this->calls->videoSeconds($consult->id), 'patient_words_enc' => $ready->patientBytes,
            'record_words_enc' => $ready->recordBytes, 'content_hash' => $patientHash, 'record_hash' => $recordHash,
            'seal' => $seal['seal'], 'seal_key_id' => $seal['key_id'], 'check_number_enc' => str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT),
        ]);
        $prescription->update(['status' => $old === null ? 'signed' : 'amended', 'current_version_id' => $draft->id]);
        if ($consult->status === 'ended') {
            $this->closing->close($consult, 'signed', $closeReason, $doctor->id);
        }
        $this->hidden->write($doctor, $prescription, $draft);
        $this->patient->signed($prescription, $draft, $old?->id, $doctor->id);
        $this->audit->audit('prescription.signed', $draft, after: ['number' => $prescription->number, 'version_no' => $draft->version_no, 'status' => 'signed']);
        $this->tell($prescription->id, $old?->id, $draft->id);

        return new Signed($prescription->id, $draft->id, $now, false);
    }

    /** A second tap, or a second key: the words that were seen are signed already, and when. Other words were not. */
    private function thereAlready(Prescription $prescription, string $wordsHash): Signed
    {
        $current = $prescription->versions->firstWhere('id', $prescription->current_version_id);
        $isThis = $current?->signed_at !== null && $current->status === 'signed'
            && hash_equals(hash('sha256', $current->content_hash.$current->record_hash), $wordsHash);

        return $isThis ? new Signed($prescription->id, $current->id, $current->signed_at, true) : throw new RxProblem('nothing_to_sign');
    }

    private function assertComplete(Prepared $ready, PrescriptionVersion $draft): void
    {
        $why = match (true) {
            trim((string) $draft->diagnosis_enc) === '' => 'diagnosis_missing',
            $ready->missingFacts !== [] => 'facts_missing',
            $draft->items->isEmpty() && $draft->tests->isEmpty() && $draft->advice_bn === null && $draft->advice_en === null => 'nothing_written',
            $ready->result->stops() !== [] => 'stopped',
            WarningRows::open($ready->result, $ready->answers) !== [] => 'answers_missing',
            default => null,
        };
        if ($why !== null) {
            throw new RxProblem($why, facts: $why === 'facts_missing' ? ['missing' => $ready->missingFacts] : []);
        }
    }

    private function tell(string $prescriptionId, ?string $oldVersionId, string $versionId): void
    {
        DB::afterCommit(static function () use ($prescriptionId, $oldVersionId, $versionId): void {
            PrescriptionSigned::dispatchIf($oldVersionId === null, $prescriptionId, $versionId);
            if ($oldVersionId !== null) {
                PrescriptionReplaced::dispatch($prescriptionId, $oldVersionId, $versionId);
            }
        });
    }
}
