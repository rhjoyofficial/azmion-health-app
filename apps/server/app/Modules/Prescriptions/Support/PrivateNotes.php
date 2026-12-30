<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Models\User;
use App\Modules\Accounts\Support\HiddenItemType;
use App\Modules\Accounts\Support\PrivacyFilter;
use App\Modules\Prescriptions\Models\PrescriptionPrivateConflict;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The notes "this may not go together with a medicine you keep private" (plan-WP-17 decision 17), each only for a reader who may see the
 * hidden prescription as well. Whoever may not gets nothing, and nothing says that there is something.
 */
final readonly class PrivateNotes
{
    public function __construct(private PrivacyFilter $privacy) {}

    /**
     * Whoever may read the prescription itself is asked by the caller.
     *
     * @return Collection<int, PrivateNote>
     */
    public function of(User $viewer, string $personId, string $versionId): Collection
    {
        $rows = self::rows()->where('line.version_id', $versionId)->orderBy('line.sort')->orderBy('prescription_private_conflicts.id')->get();
        if ($rows->isEmpty()) {
            return new Collection;
        }
        $hides = $this->privacy->hidesMany(array_values($rows->map(static fn (PrescriptionPrivateConflict $row): array => [$viewer, $personId, (string) $row->getAttribute('hidden_prescription_id')])->all()),
            HiddenItemType::Prescription->value);

        return $rows->values()->reject(static fn (PrescriptionPrivateConflict $row, int $index): bool => $hides[$index])->map(PrivateNote::of(...))->values();
    }

    /** @return Builder<PrescriptionPrivateConflict> with the line, the hidden medicine and its prescription */
    public static function rows(): Builder
    {
        return PrescriptionPrivateConflict::query()->select('prescription_private_conflicts.*')
            ->join('prescription_items as line', 'line.id', '=', 'prescription_private_conflicts.item_id')
            ->join('prescription_items as other', 'other.id', '=', 'prescription_private_conflicts.hidden_item_id')
            ->join('prescription_versions as other_version', 'other_version.id', '=', 'other.version_id')
            ->addSelect(['line.id as line_id', 'line.sort as line_sort', 'line.name_snapshot as line_name', 'line.version_id as line_version_id',
                'other.name_snapshot as other_name', 'other_version.prescription_id as hidden_prescription_id']);
    }
}
