<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\StillSignedIn;
use App\Core\RuleSets\RuleSetKind;
use App\Core\RuleSets\RuleSetService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Prescriptions\Models\Ingredient;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Prescriptions\Support\RxAccess;
use App\Modules\Prescriptions\Support\RxLocks;
use App\Modules\Prescriptions\Support\RxProblem;
use App\Modules\Prescriptions\Support\WritingRules;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Opens a change of a signed prescription (plan-WP-17 decision 26): a copy as a new draft. The signed version stays valid until the new one
 * is signed. The answers to the warnings are not copied: the doctor reads them again.
 */
final class StartChange
{
    public function __construct(
        private readonly RxAccess $access,
        private readonly RxLocks $locks,
        private readonly StillSignedIn $signedIn,
        private readonly WritingRules $rules,
        private readonly RuleSetService $sets,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /** @param  string  $reason  the patient reads it too */
    public function handle(User $doctor, string $prescriptionId, string $reason): PrescriptionVersion
    {
        $row = $this->access->ownPrescription($doctor, $prescriptionId);

        return DB::transaction(function () use ($doctor, $row, $reason): PrescriptionVersion {
            $this->locks->person($row->person_id);
            $this->signedIn->assert($doctor->id);
            $consult = $this->locks->consult($row->consult_id);
            $prescription = $this->locks->prescription($row->id);
            if (! $this->access->isInsideWindow($consult)) {
                throw new RxProblem('too_late');
            }
            $signed = $prescription->versions->firstWhere('id', $prescription->current_version_id);
            if ($signed === null || $signed->status !== 'signed') {
                throw new RxProblem($signed?->status === 'cancelled' ? 'was_cancelled' : 'not_signed');
            }
            // A second tap finds the change that is open.
            $open = $this->rules->draftOf($prescription);
            if ($open !== null) {
                return $open;
            }
            $draft = $this->copy($signed, trim($reason));
            // Not which reason: it may name an illness, and it stands in the version.
            $this->audit->audit('prescription.change_started', $draft, after: ['number' => $prescription->number, 'version_no' => $draft->version_no, 'reason_given' => true]);

            return $draft;
        }, 3);
    }

    private function copy(PrescriptionVersion $signed, string $reason): PrescriptionVersion
    {
        $now = $this->clock->now();
        $next = (int) PrescriptionVersion::query()->where('prescription_id', $signed->prescription_id)->max('version_no') + 1;
        $draft = PrescriptionVersion::query()->create([
            'prescription_id' => $signed->prescription_id, 'version_no' => $next, 'status' => 'draft', 'amend_reason' => $reason,
            'diagnosis_enc' => $signed->diagnosis_enc, 'advice_bn' => $signed->advice_bn, 'advice_en' => $signed->advice_en,
            'follow_up_after_days' => $signed->follow_up_after_days, 'safety_facts_enc' => $signed->safety_facts_enc,
            'rule_set_id' => $this->sets->pin(RuleSetKind::MedicineRules), 'paper_size' => $signed->paper_size, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $ids = [];
        foreach ($signed->items()->with('ingredients')->orderBy('sort')->get() as $item) {
            $copy = $item->replicate(['version_id', 'continues_item_id']);
            $copy->forceFill(['id' => strtolower((string) Str::uuid7()), 'version_id' => $draft->id,
                'continues_item_id' => $item->continues_item_id === null ? null : $ids[$item->continues_item_id], 'created_at' => $now, 'updated_at' => $now])->save();
            $ids[$item->id] = $copy->id;
            DB::table('prescription_item_ingredients')->insert($item->ingredients
                ->map(static fn (Ingredient $one): array => ['item_id' => $copy->id, 'version_id' => $draft->id, 'ingredient_id' => $one->id])->all());
        }
        foreach ($signed->tests()->orderBy('sort')->get() as $test) {
            $test->replicate(['version_id'])->forceFill(['version_id' => $draft->id, 'created_at' => $now, 'updated_at' => $now])->save();
        }

        return $draft->refresh();
    }
}
