<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Modules\Prescriptions\Checks\CheckResult;
use App\Modules\Prescriptions\Checks\Finding;
use App\Modules\Prescriptions\Checks\Level;
use App\Modules\Prescriptions\Models\PrescriptionPrivateWarning;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Prescriptions\Models\PrescriptionWarning;
use Carbon\CarbonImmutable;

/**
 * The warnings of a draft as rows (plan-WP-17 decisions 9 and 18): what is quiet, and what the doctor has answered. A stop is never a row,
 * and neither is a question that waits: the page and the signing ask the checker again, so nothing old can count.
 */
final class WarningRows
{
    public const int REASON_MIN = 10;

    /**
     * The answers that stand now, by Finding::key().
     *
     * @return array<string, string|null> the reason or the word of the answer
     */
    public function answers(PrescriptionVersion $version): array
    {
        $answers = [];
        foreach (PrescriptionWarning::query()->where('version_id', $version->id)->where('severity', '<>', 'info')->with('privateWarning')->get() as $row) {
            $answers[$row->code.'|'.($row->item_id ?? '')] = $row->privateWarning === null ? $row->override_reason_enc : $row->privateWarning->reason_enc;
        }

        return $answers;
    }

    /** Does this answer do for this finding? */
    public static function answered(Finding $finding, bool $isThere, ?string $answer): bool
    {
        $words = trim((string) $answer);

        return match (true) {
            ! $isThere => false,
            $finding->level === Level::Serious => mb_strlen($words) >= self::REASON_MIN,
            $finding->asks === 'in_person' => in_array($words, ['yes', 'no'], true),
            default => true,
        };
    }

    /**
     * The findings that still wait for the doctor.
     *
     * @param  array<string, string|null>  $answers
     * @return list<Finding>
     */
    public static function open(CheckResult $result, array $answers): array
    {
        return array_values(array_filter($result->toAnswer(),
            static fn (Finding $one): bool => ! self::answered($one, array_key_exists($one->key(), $answers), $answers[$one->key()] ?? null)));
    }

    /** What the record says of the answer: the doctor's own words may name a medicine that was shown to this doctor alone. */
    public static function recordReason(Finding $finding, ?string $reason): ?string
    {
        return $reason === null || $finding->shownNoteId === null ? $reason : RxText::in('en', 'rx_check.shown_answer');
    }

    /**
     * Writes the rows anew.
     *
     * @param  array<string, string|null>  $answers
     */
    public function write(PrescriptionVersion $version, CheckResult $result, array $answers, CarbonImmutable $now): void
    {
        PrescriptionWarning::query()->where('version_id', $version->id)->delete();
        foreach ($result->findings as $finding) {
            $key = $finding->key();
            $severity = $finding->level->severity();
            $isAnswered = self::answered($finding, array_key_exists($key, $answers), $answers[$key] ?? null);
            if ($severity === null || ($finding->level->needsAnswer() && ! $isAnswered)) {
                continue;
            }
            $words = trim((string) ($answers[$key] ?? ''));
            $reason = $finding->level->needsAnswer() && $words !== '' ? $words : null;
            $row = PrescriptionWarning::query()->create([
                'version_id' => $version->id, 'kind' => $finding->kind, 'code' => $finding->code, 'item_id' => $finding->itemId,
                'detail_enc' => $finding->recordText(), 'severity' => $severity, 'acknowledged_by_doctor' => $finding->level->needsAnswer(),
                'override_reason_enc' => self::recordReason($finding, $reason), 'created_at' => $now, 'updated_at' => $now,
            ]);
            if ($finding->shownNoteId !== null) {
                PrescriptionPrivateWarning::query()->create(['warning_id' => $row->id, 'version_id' => $version->id, 'conflict_id' => $finding->shownNoteId,
                    'detail_enc' => $finding->textEn, 'reason_enc' => $reason, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
    }
}
