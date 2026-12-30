<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Reads;

use App\Modules\Prescriptions\Models\Ingredient;
use App\Modules\Prescriptions\Models\Medicine;

/**
 * What the list says today about medicines and contents that a doctor kept earlier (plan-WP-19 decision 10). One that has left the list,
 * or that is never written by telemedicine, is not here: nobody takes it into a prescription.
 */
final readonly class MedicinesNow
{
    /**
     * @param  list<string>  $ids
     * @return array<string, array{id: string, name: string, contents: list<array{id: string, name: string}>, strength: string|null, form: string, maker: string|null, never: bool, looksLike: list<string>}> RxMedicineHit by id
     */
    public function of(array $ids): array
    {
        $found = [];
        foreach (Medicine::query()->with('ingredients')->whereKey($ids)->where('is_active', true)->whereNotNull('contents_closed_at')->get() as $one) {
            if ($one->ingredients->contains('never_remote', true)) {
                continue;
            }
            $found[$one->id] = [
                'id' => $one->id, 'name' => mb_strtoupper($one->brand_name),
                'contents' => array_values($one->ingredients->sortBy('name')->map(static fn (Ingredient $in): array => ['id' => $in->id, 'name' => $in->name])->all()),
                'strength' => $one->strength, 'form' => $one->form, 'maker' => $one->manufacturer, 'never' => false, 'looksLike' => [],
            ];
        }

        return $found;
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, string> the brand by id, also of one that has left the list
     */
    public function names(array $ids): array
    {
        return Medicine::query()->whereKey($ids)->pluck('brand_name', 'id')->map(static fn (string $brand): string => mb_strtoupper($brand))->all();
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, string> name of the content by id
     */
    public function contents(array $ids): array
    {
        return Ingredient::query()->whereKey($ids)->where('never_remote', false)->pluck('name', 'id')->all();
    }
}
