<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

/**
 * The two alias pairs of the catalogue (plan-WP-09 decision 33): each pair is one right under two names (spec/03 lists
 * it under two modules), so the matrix gives both keys the same letters and the role editor writes them together.
 */
final class PermissionAliases
{
    /** @var list<array{0: string, 1: string}> */
    public const array PAIRS = [
        ['admin.web_pages.edit', 'web.pages.edit'],
        ['admin.clinical_rules.manage', 'prescriptions.medicine_rules.edit'],
    ];

    /**
     * The keys with the other key of every pair they touch, each once, sorted.
     *
     * @param  array<array-key, string>  $keys
     * @return list<string>
     */
    public static function expand(array $keys): array
    {
        $all = array_values($keys);
        foreach (self::PAIRS as [$first, $second]) {
            if (in_array($first, $all, true) || in_array($second, $all, true)) {
                $all[] = $first;
                $all[] = $second;
            }
        }
        $all = array_values(array_unique($all));
        sort($all, SORT_STRING);

        return $all;
    }
}
