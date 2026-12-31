<?php

declare(strict_types=1);

namespace App\Modules\Perks\Support;

use App\Core\Ui\Words;

/** A discount in words: "3 %, at most 100 taka", "50 taka". */
final class PerkWords
{
    public static function discount(?int $bp, ?int $mostTaka): string
    {
        return match (true) {
            $bp === null => Words::get('perks_admin.discount.fixed', ['taka' => (int) $mostTaka]),
            $mostTaka === null => Words::get('perks_admin.discount.percent', ['percent' => self::percent($bp)]),
            default => Words::get('perks_admin.discount.percent_most', ['percent' => self::percent($bp), 'taka' => $mostTaka]),
        };
    }

    /** 350 => "3.5" */
    private static function percent(int $bp): string
    {
        return rtrim(rtrim(sprintf('%d.%02d', intdiv($bp, 100), $bp % 100), '0'), '.');
    }
}
