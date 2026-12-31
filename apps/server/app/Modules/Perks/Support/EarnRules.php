<?php

declare(strict_types=1);

namespace App\Modules\Perks\Support;

use App\Core\Settings\SettingsService;
use App\Modules\Perks\Models\TokenEarnRule;
use Carbon\CarbonImmutable;

/**
 * How many tokens a consult earns (plan-WP-14 decision 6): the first rule that fits, else the setting, and never more than the ceiling. So a
 * lower ceiling makes new tokens fewer and leaves nobody waiting.
 */
final readonly class EarnRules
{
    /** In one row; the database says the same. */
    public const int AT_MOST = 100_000;

    private const int FULL_BP = 10_000;

    public function __construct(private SettingsService $settings) {}

    /** The rule of the day on which the consult ended: the highest priority first, then the narrower one. */
    public function find(string $bookingId, int $taka, CarbonImmutable $consultEndedAt): ?TokenEarnRule
    {
        // The database compares, so this module never learns whose consult it was or what for.
        return TokenEarnRule::query()->whereIn('transaction_type', ['consult', 'any'])->where('is_active', true)->whereNull('partner_service_id')
            ->where('valid_from', '<=', $consultEndedAt)->whereRaw('(valid_to IS NULL OR valid_to > ?)', [$consultEndedAt])
            ->whereRaw('coalesce(min_amount_taka, 0) <= ? AND (max_amount_taka IS NULL OR max_amount_taka >= ?)', [$taka, $taka])
            // Every column with its table: a booking has a speciality of its own.
            ->whereRaw(<<<'SQL'
                EXISTS (SELECT 1 FROM bookings b WHERE b.id = ?
                    AND (token_earn_rules.booking_kind IS NULL OR token_earn_rules.booking_kind = b.kind)
                    AND (token_earn_rules.mode IS NULL OR token_earn_rules.mode = b.mode)
                    AND (token_earn_rules.doctor_id IS NULL OR token_earn_rules.doctor_id = b.doctor_id)
                    AND (token_earn_rules.speciality_id IS NULL OR EXISTS (SELECT 1 FROM doctor_specialities s
                        WHERE s.doctor_id = b.doctor_id AND s.speciality_id = token_earn_rules.speciality_id)))
                SQL, [$bookingId])
            ->orderByDesc('priority')->orderByRaw("doctor_id IS NULL, speciality_id IS NULL, num_nonnulls(booking_kind, mode, min_amount_taka, max_amount_taka) DESC, transaction_type = 'any', id")
            ->first();
    }

    public function tokens(?TokenEarnRule $rule, int $taka): int
    {
        $byRule = $rule->fixed_tokens ?? $taka * ($rule->tokens_per_taka ?? $this->settings->int('tokens.default_earn_per_taka'));

        return min($byRule, $this->ceiling($taka), self::AT_MOST);
    }

    /** `tokens.max_earn_bp` of what was paid, in tokens. */
    public function ceiling(int $taka): int
    {
        return intdiv($taka * $this->settings->int('tokens.max_earn_bp') * $this->settings->int('tokens.per_taka'), self::FULL_BP);
    }
}
