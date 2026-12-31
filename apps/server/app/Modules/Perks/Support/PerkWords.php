<?php

declare(strict_types=1);

namespace App\Modules\Perks\Support;

use App\Core\Ui\Words;
use App\Modules\Perks\Models\TokenEarnRule;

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

    /** What a rule gives: "2 tokens for each taka", "3000 tokens for each consult". */
    public static function gives(TokenEarnRule $rule): string
    {
        return $rule->fixed_tokens === null
            ? Words::get('perks_admin.gives.rate', ['tokens' => (int) $rule->tokens_per_taka])
            : Words::get('perks_admin.gives.fixed', ['tokens' => $rule->fixed_tokens]);
    }

    /** 350 => "3.5" */
    private static function percent(int $bp): string
    {
        return rtrim(rtrim(sprintf('%d.%02d', intdiv($bp, 100), $bp % 100), '0'), '.');
    }
}
