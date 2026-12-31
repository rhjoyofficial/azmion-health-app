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

    /** Which consults a rule is for, everything that narrows it: "Audio, Dr Rima Sultana, 600 taka or more". */
    public static function whom(TokenEarnRule $rule, ?string $doctor, ?string $speciality): string
    {
        [$min, $max] = [$rule->min_amount_taka, $rule->max_amount_taka];
        $parts = array_filter([
            $rule->booking_kind === null ? null : Words::get("perks_admin.booking_kind.{$rule->booking_kind}"),
            $rule->mode === null ? null : Words::get("perks_admin.mode.{$rule->mode}"),
            $speciality,
            $rule->doctor_id === null ? null : $doctor ?? Words::get('perks_admin.rules.gone'),
            match (true) {
                $max !== null => Words::get('perks_admin.rules.price_between', ['from' => self::discount(null, $min ?? 0), 'to' => self::discount(null, $max)]),
                $min !== null => Words::get('perks_admin.rules.from_price', ['from' => self::discount(null, $min)]),
                default => null,
            },
        ]);

        return $parts === [] ? Words::get('perks_admin.rules.for_all') : implode(', ', $parts);
    }

    /** 350 => "3.5" */
    private static function percent(int $bp): string
    {
        return rtrim(rtrim(sprintf('%d.%02d', intdiv($bp, 100), $bp % 100), '0'), '.');
    }
}
