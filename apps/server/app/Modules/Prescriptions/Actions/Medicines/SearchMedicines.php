<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Actions\Medicines;

use App\Modules\Prescriptions\Models\Ingredient;
use App\Modules\Prescriptions\Models\Medicine;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The search of the writing page (plan-WP-17 decision 14): brand or content in English letters, 20 rows at most. A hit whose name looks
 * like another hit with different contents is marked, so that the page keeps them apart. Contents are found too, for a brand that is not on
 * the list. A content that is never written by telemedicine is shown as such and cannot be chosen.
 */
final class SearchMedicines
{
    public const int MIN_LETTERS = 2;

    private const int ROWS = 20;

    /** Two brands of so much likeness are kept apart on the page (trigram likeness, 0 to 1). */
    private const float LOOKS_ALIKE = 0.45;

    /**
     * @return array{medicines: list<array{id: string, name: string, contents: list<array{id: string, name: string}>, strength: string|null, form: string, maker: string|null, never: bool, looksLike: list<string>}>, contents: list<array{id: string, name: string, never: bool}>}
     */
    public function handle(string $words): array
    {
        $words = trim((string) preg_replace('/\s+/', ' ', $words));
        if (mb_strlen($words) < self::MIN_LETTERS) {
            return ['medicines' => [], 'contents' => []];
        }
        $like = '%'.addcslashes($words, '\\%_').'%';
        $start = addcslashes($words, '\\%_').'%';
        $medicines = Medicine::query()->with('ingredients')->where('is_active', true)->whereNotNull('contents_closed_at')
            ->where(fn (Builder $q) => $q->where('brand_name', 'ilike', $like)->orWhere('generic_name', 'ilike', $like))
            ->orderByRaw('CASE WHEN brand_name ILIKE ? THEN 0 WHEN generic_name ILIKE ? THEN 1 ELSE 2 END', [$start, $start])
            ->orderBy('brand_name')->orderBy('strength')->orderBy('id')->limit(self::ROWS)->get();

        return [
            'medicines' => array_values($medicines->map(fn (Medicine $one): array => [
                'id' => $one->id, 'name' => mb_strtoupper($one->brand_name), 'contents' => self::contents($one), 'strength' => $one->strength, 'form' => $one->form,
                'maker' => $one->manufacturer, 'never' => $one->ingredients->contains('never_remote', true), 'looksLike' => $this->alike($one),
            ])->all()),
            'contents' => array_values(Ingredient::query()->where('name', 'ilike', $like)->orderByRaw('CASE WHEN name ILIKE ? THEN 0 ELSE 1 END', [$start])->orderBy('name')->orderBy('id')->limit(self::ROWS)
                ->get()->map(static fn (Ingredient $one): array => ['id' => $one->id, 'name' => $one->name, 'never' => $one->never_remote])->all()),
        ];
    }

    /**
     * Brands of the whole active list that look like this one and hold something else: asked of the list and not of the hits, because the
     * dangerous one may stand on no page at all.
     *
     * @return list<string>
     */
    private function alike(Medicine $medicine): array
    {
        return array_values(array_map(strval(...), DB::table('medicines')->where('is_active', true)->whereRaw('lower(generic_name) <> lower(?)', [$medicine->generic_name])
            ->whereRaw('brand_name % ?', [$medicine->brand_name])->whereRaw('similarity(brand_name, ?) >= ?', [$medicine->brand_name, self::LOOKS_ALIKE])
            ->whereRaw('lower(brand_name) <> lower(?)', [$medicine->brand_name])->distinct()->orderBy('brand_name')->limit(3)->pluck('brand_name')->all()));
    }

    /** @return list<array{id: string, name: string}> */
    private static function contents(Medicine $medicine): array
    {
        return array_values($medicine->ingredients->sortBy('name')->map(static fn (Ingredient $one): array => ['id' => $one->id, 'name' => $one->name])->all());
    }
}
