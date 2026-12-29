<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Core\Http\ETag;
use App\Modules\Prescriptions\Checks\CheckResult;
use App\Modules\Prescriptions\Checks\Finding;
use App\Modules\Prescriptions\Models\Ingredient;
use App\Modules\Prescriptions\Models\PrescriptionItem;
use App\Modules\Prescriptions\Models\PrescriptionTest;

/** A draft as the page keeps it: the same fields it sends back (SaveDraftRequest), and the warnings with the answers that stand. */
final class DraftJson
{
    /** @return array<string, mixed> RxDraft */
    public static function of(SavedDraft $saved, string $locale): array
    {
        $version = $saved->version;
        $version->loadMissing(['items.ingredients', 'items.medicine', 'tests']);

        return [
            'prescriptionId' => $saved->prescription->id,
            'number' => $saved->prescription->number,
            'versionNo' => $version->version_no,
            'version' => ETag::of('prescription_versions', $version->id),
            'savedAt' => $version->updated_at->toIso8601ZuluString(),
            'changeReason' => $version->amend_reason,
            'diagnosis' => $version->diagnosis_enc,
            'adviceBn' => $version->advice_bn,
            'adviceEn' => $version->advice_en,
            'followUpAfterDays' => $version->follow_up_after_days,
            'facts' => SafetyFacts::fromJson($version->safety_facts_enc)->toArray(),
            'lines' => $version->items->sortBy('sort')->map(self::line(...))->values()->all(),
            'tests' => $version->tests->sortBy('sort')->map(static fn (PrescriptionTest $test): array => ['name' => $test->test_name, 'note' => $test->note])->values()->all(),
            'check' => self::check($saved->result, $saved->answers, $locale),
        ];
    }

    /**
     * @param  array<string, string|null>  $answers
     * @return array<string, mixed> RxCheck
     */
    public static function check(CheckResult $result, array $answers, string $locale): array
    {
        return [
            'findings' => array_map(static fn (Finding $one): array => [
                'key' => $one->key(), 'level' => $one->level->value, 'kind' => $one->kind, 'lineKey' => $one->itemId, 'text' => $one->text($locale), 'asks' => $one->asks,
                'sayDoNotStop' => $one->sayDoNotStop, 'answered' => WarningRows::answered($one, array_key_exists($one->key(), $answers), $answers[$one->key()] ?? null),
                'answer' => $answers[$one->key()] ?? null,
            ], $result->findings),
            'pairs' => $result->pairsKnown, 'contents' => $result->contentsKnown, 'pregnancyRules' => $result->pregnancyRules, 'sampleRules' => $result->sampleRules,
        ];
    }

    /** @return array<string, mixed> RxLine */
    private static function line(PrescriptionItem $item): array
    {
        return [
            'key' => $item->id, 'medicineId' => $item->medicine_id, 'name' => $item->name_snapshot, 'strength' => $item->strength,
            'contents' => $item->ingredients->sortBy('name')->map(static fn (Ingredient $one): array => ['id' => $one->id, 'name' => $one->name])->values()->all(),
            'route' => $item->route, 'kind' => $item->schedule_kind, 'unit' => $item->dose_unit,
            'morning' => self::amount($item->dose_morning), 'noon' => self::amount($item->dose_noon), 'night' => self::amount($item->dose_night),
            'amount' => self::amount($item->dose_amount), 'maxPerDay' => self::amount($item->max_per_day),
            'everyHours' => $item->every_hours, 'stepDays' => $item->step_days, 'weekDays' => $item->week_days, 'monthDay' => $item->month_day,
            'food' => $item->timing_kind, 'foodMinutes' => $item->timing_minutes, 'days' => $item->duration_days, 'untilNextVisit' => $item->until_next_visit,
            'ownWords' => $item->instructions_bn, 'ownWordsAgree' => $item->own_words_agree, 'continuesKey' => $item->continues_item_id,
            'priorPaperId' => $item->prior_evidence_vault_item_id, 'priorPaperSeen' => $item->prior_evidence_confirmed,
            'sentence' => ['bn' => (new DosePlan)->sentence(DoseLine::of($item), 'bn', continues: $item->continues_item_id !== null),
                'en' => (new DosePlan)->sentence(DoseLine::of($item), 'en', continues: $item->continues_item_id !== null)],
        ];
    }

    private static function amount(?string $amount): ?string
    {
        return $amount === null ? null : DoseAmount::text((int) DoseAmount::tenths($amount));
    }
}
