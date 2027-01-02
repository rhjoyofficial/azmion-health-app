<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Actions\Drafts;

use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Core\RuleSets\RuleSetKind;
use App\Core\RuleSets\RuleSetService;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Calls\Support\ConsultState;
use App\Modules\Prescriptions\Checks\CheckPrescription;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionTest;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Prescriptions\Support\DraftLines;
use App\Modules\Prescriptions\Support\PrescriptionNumber;
use App\Modules\Prescriptions\Support\RxAccess;
use App\Modules\Prescriptions\Support\RxLocks;
use App\Modules\Prescriptions\Support\RxProblem;
use App\Modules\Prescriptions\Support\SafetyFacts;
use App\Modules\Prescriptions\Support\SavedDraft;
use App\Modules\Prescriptions\Support\WarningRows;
use App\Modules\Prescriptions\Support\WritingRules;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Saves the whole draft of a consult (plan-WP-17 decisions 1 to 7): the page sends everything it has with the version it knows. The first
 * save makes the prescription with its number. Then the checker runs, what is quiet or answered becomes a row, and what waits is told on
 * the page. A stop does not stop the saving: the doctor's words are never lost for a rule.
 *
 * Also the door for WP-19 (templates, favourites) and WP-20: a line they propose comes in here and is checked as if typed.
 */
final class SaveDraft
{
    public function __construct(
        private readonly RxAccess $access,
        private readonly RxLocks $locks,
        private readonly WritingRules $rules,
        private readonly DraftLines $lines,
        private readonly PrescriptionNumber $numbers,
        private readonly CheckPrescription $checker,
        private readonly WarningRows $warnings,
        private readonly RuleSetService $sets,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  array<string, mixed>  $draft  checked by SaveDraftRequest
     * @param  string|null  $version  the version the page knows; null: it knows of no draft
     * @return SavedDraft the draft as it stands now, with what the checker says
     *
     * @throws StaleWrite saved in another window
     * @throws RxProblem draft_unknown, signed, too_late, money_goes_back, closed_without_care
     * @throws ValidationException a line that cannot stand
     */
    public function handle(User $doctor, string $consultId, array $draft, ?string $version): SavedDraft
    {
        return DB::transaction(function () use ($doctor, $consultId, $draft, $version): SavedDraft {
            $this->access->ownConsult($doctor, $consultId);
            $consult = $this->locks->consult($consultId);
            $living = $this->rules->living($consultId);
            $this->rules->assertMayWrite($consult, $living);
            $current = $living === null ? null : $this->rules->draftOf($living);
            if ($current !== null) {
                ETag::check('prescription_versions', $current->id, $version);
            } elseif ($version !== null) {
                throw new StaleWrite;
            }
            $prescription = $living ?? $this->begin($consult);
            $row = $current ?? $this->firstVersion($prescription);

            // The time of the row belongs to ETag::touch() alone: it always goes on from the last one, also when the clock stands or goes back.
            $row->timestamps = false;
            $row->update([
                'diagnosis_enc' => self::text($draft['diagnosis'] ?? null),
                'advice_bn' => self::text($draft['adviceBn'] ?? null),
                'advice_en' => self::text($draft['adviceEn'] ?? null),
                'follow_up_after_days' => $draft['followUpAfterDays'] ?? null,
                'safety_facts_enc' => SafetyFacts::fromArray((array) ($draft['facts'] ?? []))->toJson(),
                'rule_set_id' => $this->sets->pin(RuleSetKind::MedicineRules),
                ...(array_key_exists('aiDraftId', $draft) ? ['ai_draft_id' => self::draftOf($consultId, $draft['aiDraftId'])] : []),
            ]);
            $this->lines->write($doctor, $prescription, $row, array_values((array) ($draft['lines'] ?? [])));
            $this->tests($row->id, array_values((array) ($draft['tests'] ?? [])));

            $answers = [];
            foreach ((array) ($draft['answers'] ?? []) as $answer) {
                $answers[(string) $answer['key']] = self::text($answer['text'] ?? null);
            }
            $result = $this->checker->check($row, $prescription, $consult);
            $this->warnings->write($row, $result, $answers, $this->clock->now());
            ETag::touch('prescription_versions', $row->id);

            $fresh = PrescriptionVersion::query()->findOrFail($row->id);

            return new SavedDraft($prescription, $fresh, $consult, $result, $this->warnings->answers($fresh));
        }, 3);
    }

    /** A draft of another consult, or none at all, is one answer. */
    private static function draftOf(string $consultId, mixed $draftId): ?string
    {
        if ($draftId === null) {
            return null;
        }

        return is_string($draftId) && DB::table('ai_drafts')->where('id', $draftId)->where('consult_id', $consultId)->exists()
            ? $draftId : throw new RxProblem('draft_unknown', 422, 'aiDraftId');
    }

    private function begin(ConsultState $consult): Prescription
    {
        $now = $this->clock->now();

        return Prescription::query()->create([
            'consult_id' => $consult->id, 'person_id' => $consult->personId, 'doctor_id' => $consult->doctorId, 'number' => $this->numbers->next($now),
            'status' => 'draft', 'qr_token' => self::code(), 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    private function firstVersion(Prescription $prescription): PrescriptionVersion
    {
        $now = $this->clock->now();
        $row = PrescriptionVersion::query()->create([
            'prescription_id' => $prescription->id, 'version_no' => 1, 'status' => 'draft', 'rule_set_id' => $this->sets->pin(RuleSetKind::MedicineRules),
            'paper_size' => $this->settings->enum('rx.paper_size'), 'created_at' => $now, 'updated_at' => $now,
        ]);

        return $row->refresh();
    }

    /** @param  list<array{name: string, note?: string|null}>  $tests */
    private function tests(string $versionId, array $tests): void
    {
        PrescriptionTest::query()->where('version_id', $versionId)->delete();
        foreach ($tests as $i => $test) {
            PrescriptionTest::query()->create(['version_id' => $versionId, 'test_name' => trim($test['name']), 'note' => self::text($test['note'] ?? null), 'sort' => $i + 1]);
        }
    }

    /** The code of the QR page: 26 letters and digits without the ones that look alike, 130 random bits (decision 32). */
    private static function code(): string
    {
        $code = '';
        for ($i = 0; $i < 26; $i++) {
            $code .= '0123456789ABCDEFGHJKMNPQRSTVWXYZ'[random_int(0, 31)];
        }

        return $code;
    }

    private static function text(mixed $value): ?string
    {
        $text = is_string($value) ? trim($value) : '';

        return $text === '' ? null : $text;
    }
}
