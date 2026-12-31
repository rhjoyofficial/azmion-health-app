<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Reads;

use App\Core\Audit\AccessLogger;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionItem;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Prescriptions\Support\PatientPapers;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use stdClass;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The medicines on the prescriptions of a person, for the helper of the patients (plan-WP-21 decision 11). A reader who may not see
 * prescriptions gets nothing and no reason, so that nobody learns from it that something is hidden.
 *
 * Every door here asks for the right of this moment and writes the line into the access log itself when somebody else than the person
 * reads, so no caller can forget it. One question is one line, however many medicines there are.
 */
final readonly class OwnMedicines
{
    /** The newest ones. A technical end. */
    private const int PAPERS = 50;

    public function __construct(private PatientPapers $papers, private AccessLogger $log) {}

    /**
     * What counts now: signed, not replaced, not cancelled.
     *
     * @return list<array{id: string, name: string, contents: list<array{id: string, name: string}>}> newest first, each name once; no contents: the doctor typed the name
     */
    public function all(User $reader, string $personId): array
    {
        $basis = $this->basis($reader, $personId);
        $found = $basis === null ? [] : $this->now($reader, $personId);
        if ($basis !== null && $found !== []) {
            $this->logRead($basis, $personId, Person::query()->findOrFail($personId));
        }

        return $found;
    }

    /**
     * One that counts now, for somebody who opens it.
     *
     * @return array{id: string, name: string, contents: list<array{id: string, name: string}>}|null null: not there, hidden, replaced, or of somebody else
     */
    public function open(User $reader, string $personId, string $itemId): ?array
    {
        $basis = $this->basis($reader, $personId);
        $found = $basis === null ? null : array_find($this->now($reader, $personId), static fn (array $one): bool => $one['id'] === strtolower($itemId));
        if ($basis !== null && $found !== null) {
            $this->logRead($basis, $personId, Prescription::query()->where('current_version_id', PrescriptionItem::query()->whereKey($found['id'])->value('version_id'))->firstOrFail());
        }

        return $found;
    }

    /**
     * The names of medicines that something else points at: those on a paper this reader may see now, also a paper that was replaced since.
     *
     * @param  list<string>  $itemIds
     * @return array<string, string> the name by id; missing: they may not see it (any more)
     */
    public function names(User $reader, string $personId, array $itemIds): array
    {
        $basis = $itemIds === [] ? null : $this->basis($reader, $personId);
        if ($basis === null) {
            return [];
        }
        $names = PrescriptionItem::query()->whereKey($itemIds)
            ->whereIn('version_id', PrescriptionVersion::query()->whereNotNull('signed_at')->whereIn('prescription_id', $this->papers->of($reader, $personId)->select('prescriptions.id'))->select('id'))
            ->pluck('name_snapshot', 'id')->all();
        if ($names !== []) {
            $this->logRead($basis, $personId, Person::query()->findOrFail($personId));
        }

        return $names;
    }

    private function basis(User $reader, string $personId): ?PersonBasis
    {
        try {
            return $this->papers->reader($reader, $personId);
        } catch (NotFoundHttpException) {
            return null;
        }
    }

    private function logRead(PersonBasis $basis, string $personId, Model $subject): void
    {
        if ($basis !== PersonBasis::Own) {
            $this->log->log($personId, $subject, PersonAccess::accessBasis($basis));
        }
    }

    /** @return list<array{id: string, name: string, contents: list<array{id: string, name: string}>}> */
    private function now(User $reader, string $personId): array
    {
        $versions = $this->papers->of($reader, $personId)->where('prescriptions.status', '<>', 'cancelled')
            ->whereHas('currentVersion', fn ($version) => $version->where('status', 'signed'))
            ->orderByDesc('prescriptions.created_at')->orderByDesc('prescriptions.id')->limit(self::PAPERS)->pluck('current_version_id')->all();
        $items = PrescriptionItem::query()->whereIn('version_id', $versions)->get(['id', 'version_id', 'name_snapshot', 'sort'])
            ->sortBy(static fn (PrescriptionItem $item): array => [array_search($item->version_id, $versions, true), $item->sort])->unique('name_snapshot')->values();
        $contents = DB::table('prescription_item_ingredients as one')->join('ingredients', 'ingredients.id', '=', 'one.ingredient_id')
            ->whereIn('one.item_id', $items->pluck('id'))->orderBy('ingredients.name')->get(['one.item_id', 'ingredients.id', 'ingredients.name'])->groupBy('item_id');

        return array_values($items->map(static fn (PrescriptionItem $item): array => [
            'id' => $item->id, 'name' => $item->name_snapshot,
            'contents' => array_values(($contents->get($item->id) ?? collect())->map(static fn (stdClass $in): array => ['id' => (string) $in->id, 'name' => (string) $in->name])->all()),
        ])->all());
    }
}
