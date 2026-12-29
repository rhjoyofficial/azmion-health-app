<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use Illuminate\Support\Facades\DB;

/** The contents a list names, by their own or another name. What nobody knows comes back by name and stops the list (plan-WP-17 decision 10). */
final class ContentsByName
{
    /**
     * @param  list<string>  $names  small letters
     * @return array{known: array<string, string>, unknown: list<string>} name => id
     */
    public function of(array $names): array
    {
        $known = [];
        foreach (array_chunk(array_values(array_unique($names)), 1000) as $some) {
            $known += DB::table('ingredient_names')->whereIn('name', $some)->pluck('ingredient_id', 'name')->all();
            $known += DB::table('ingredients')->whereIn('name', $some)->pluck('id', 'name')->all();
        }

        return ['known' => $known, 'unknown' => array_values(array_diff(array_unique($names), array_keys($known)))];
    }
}
