<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Reads;

use App\Core\Audit\AccessLogger;
use App\Models\User;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionItem;
use App\Modules\Prescriptions\Support\PatientPapers;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The medicines on the prescriptions of a person that count now: signed, not replaced, not cancelled, and not hidden from this reader. For
 * the helper of the patients (plan-WP-21 decision 11). A reader who may not see prescriptions gets an empty list and no reason, so that
 * nobody learns from it that something is hidden.
 */
final readonly class OwnMedicines
{
    /** The newest ones. A technical end. */
    private const int PAPERS = 50;

    public function __construct(private PatientPapers $papers, private AccessLogger $log) {}

    /** @return list<array{id: string, name: string, contents: list<array{id: string, name: string}>}> newest first, each name once; no contents: the doctor typed the name */
    public function of(User $reader, string $personId): array
    {
        try {
            $versions = $this->papers->of($reader, $personId)->where('prescriptions.status', '<>', 'cancelled')
                ->whereHas('currentVersion', fn ($version) => $version->where('status', 'signed'))
                ->orderByDesc('prescriptions.created_at')->orderByDesc('prescriptions.id')->limit(self::PAPERS)->pluck('current_version_id')->all();
        } catch (NotFoundHttpException) {
            return [];
        }
        $items = PrescriptionItem::query()->whereIn('version_id', $versions)->get(['id', 'version_id', 'name_snapshot', 'sort'])
            ->sortBy(static fn (PrescriptionItem $item): array => [array_search($item->version_id, $versions, true), $item->sort])->unique('name_snapshot')->values();
        $contents = DB::table('prescription_item_ingredients as one')->join('ingredients', 'ingredients.id', '=', 'one.ingredient_id')
            ->whereIn('one.item_id', $items->pluck('id'))->orderBy('ingredients.name')->get(['one.item_id', 'ingredients.id', 'ingredients.name'])->groupBy('item_id');

        return array_values($items->map(static fn (PrescriptionItem $item): array => [
            'id' => $item->id, 'name' => $item->name_snapshot,
            'contents' => array_values(($contents->get($item->id) ?? collect())->map(static fn (object $in): array => ['id' => (string) $in->id, 'name' => (string) $in->name])->all()),
        ])->all());
    }

    /**
     * One of them, for somebody who opens it: a reading by another one than the person stands in the access log.
     *
     * @return array{id: string, name: string, contents: list<array{id: string, name: string}>}|null null: not there, hidden, replaced, or of somebody else
     */
    public function open(User $reader, string $personId, string $itemId): ?array
    {
        $found = array_find($this->of($reader, $personId), static fn (array $one): bool => $one['id'] === strtolower($itemId));
        if ($found === null) {
            return null;
        }
        $basis = $this->papers->reader($reader, $personId);
        if ($basis !== PersonBasis::Own) {
            $this->log->log($personId, Prescription::query()->where('current_version_id', PrescriptionItem::query()->whereKey($found['id'])->value('version_id'))->firstOrFail(), PersonAccess::accessBasis($basis));
        }

        return $found;
    }
}
