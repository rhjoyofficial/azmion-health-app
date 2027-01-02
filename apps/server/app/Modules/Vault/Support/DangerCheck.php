<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Core\RuleSets\NoActiveRuleSet;
use App\Core\RuleSets\RuleSetKind;
use App\Core\RuleSets\RuleSetService;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Vault\Models\CriticalValueRule;
use App\Modules\Vault\Models\ObservationType;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Holds the numbers of one save against the published danger list (plan-WP-18 decisions 25 and 27). Read the list once with limitsOf(); a
 * number that nobody can check is refused, never saved in silence.
 */
final readonly class DangerCheck
{
    public function __construct(private RuleSetService $ruleSets, private SettingsService $settings, private Clock $clock) {}

    /**
     * The lines of the list that is active now, for these codes.
     *
     * @param  list<string>  $codes
     * @param  bool  $fresh  past the cache: the list was replaced a moment ago
     * @return Collection<int, CriticalValueRule>
     *
     * @throws VaultProblem danger_check_not_ready: no list is active
     */
    public function limitsOf(array $codes, bool $fresh = false): Collection
    {
        try {
            $listId = $fresh ? DB::table('rule_sets')->where('kind', RuleSetKind::CriticalValues->value)->where('status', 'active')->value('id')
                : $this->ruleSets->active(RuleSetKind::CriticalValues)->id;
        } catch (NoActiveRuleSet) {
            $listId = null;
        }
        if (! is_string($listId)) {
            Log::error('vault.no_danger_list');
            throw new VaultProblem('danger_check_not_ready');
        }

        return CriticalValueRule::query()->where('rule_set_id', $listId)->whereIn('code', $codes)->get();
    }

    /**
     * The line for this kind of value; null: it has no limits, on purpose.
     *
     * @param  Collection<int, CriticalValueRule>  $limits
     *
     * @throws VaultProblem
     */
    public function lineFor(ObservationType $type, Collection $limits, string $field): ?CriticalValueRule
    {
        $lines = $limits->where('code', $type->code);
        $line = $lines->firstWhere('unit', $type->unit);
        if ($line === null && $lines->isNotEmpty()) {
            throw new VaultProblem('unit_not_checked', field: $field, values: ['unit' => $type->unit]);
        }
        if ($line === null && $type->needsLimits()) {
            Log::error('vault.danger_line_missing', ['code' => $type->code]);
            throw new VaultProblem('danger_check_not_ready', field: $field);
        }

        return $line;
    }

    /** The answer that is kept with the value, before anybody is told. Dangerous are TooOld and, with a true $isDangerous, Checked. */
    public function answer(ObservationType $type, ?CriticalValueRule $line, ExactNumber $number, CarbonImmutable $observedAt, CarbonImmutable $birthDate): DangerAnswer
    {
        if ($line === null) {
            return DangerAnswer::NoLimits;
        }
        if ($type->age_dependent && self::ageAt($birthDate, $observedAt) < $this->settings->int('alerts.adult_limits_min_age_years')) {
            return DangerAnswer::AgeNotCovered;
        }
        $days = $this->settings->int('alerts.value_max_age_days');

        return $days > 0 && self::isDangerous($line, $number) && $observedAt < $this->clock->now()->subDays($days) ? DangerAnswer::TooOld : DangerAnswer::Checked;
    }

    public static function isDangerous(CriticalValueRule $line, ExactNumber $number): bool
    {
        return $number->isOutside($line->low_critical, $line->high_critical);
    }

    /** Full years on the day it was measured, by the calendar of Bangladesh. */
    private static function ageAt(CarbonImmutable $birthDate, CarbonImmutable $moment): int
    {
        return (int) CarbonImmutable::parse($birthDate->format('Y-m-d'), 'UTC')->diffInYears(CarbonImmutable::parse(DhakaTime::date($moment), 'UTC'));
    }
}
