<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionItem;
use App\Modules\Prescriptions\Models\PrescriptionTest;
use App\Modules\Prescriptions\Models\PrescriptionVersion;

/**
 * What stands in the prescription of a consult as it was signed, for the count of what the doctor made of the proposals of the AI (WP-20).
 * HEALTH DATA: never in a log.
 */
final class SignedWords
{
    /** @return array{versionId: string, medicines: list<array{id: string|null, days: int|null}>, tests: list<string>, advice: string}|null null: nothing was signed */
    public function of(string $consultId): ?array
    {
        $id = Prescription::query()->where('consult_id', $consultId)->where('status', '<>', 'cancelled')->value('current_version_id');
        $version = is_string($id) ? PrescriptionVersion::query()->whereNotNull('signed_at')->find($id) : null;
        if ($version === null) {
            return null;
        }

        return [
            'versionId' => $version->id,
            'medicines' => array_values(PrescriptionItem::query()->where('version_id', $version->id)->orderBy('sort')->get(['id', 'medicine_id', 'duration_days'])
                ->map(static fn (PrescriptionItem $item): array => ['id' => $item->medicine_id, 'days' => $item->duration_days])->all()),
            'tests' => array_values(PrescriptionTest::query()->where('version_id', $version->id)->orderBy('sort')->get(['id', 'test_name'])->map(static fn (PrescriptionTest $test): string => $test->test_name)->all()),
            'advice' => trim($version->advice_bn."\n".$version->advice_en),
        ];
    }
}
