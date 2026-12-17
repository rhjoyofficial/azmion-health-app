<?php

declare(strict_types=1);

namespace App\Core\Settings\Checks;

use App\Core\Settings\SettingsService;
use Carbon\CarbonImmutable;
use Closure;

/**
 * A rule between two settings (spec/08 section 4). Saving either key tests the new value against every value the
 * other key can take from the save's effective_from on, at every scope (plan-WP-05 R11, SettingsService::valuesFrom):
 * a global value against a doctor override, today's value against one scheduled for next month.
 *
 *   return SettingPair::problem(self::FIRST, self::SECOND, $key, $value, $effectiveFrom, $settings, $this->broken(...));
 *
 * where broken(mixed $first, mixed $second): ?string says why a pair of values breaks the rule.
 */
final class SettingPair
{
    /** @param  Closure(mixed, mixed): ?string  $broken */
    public static function problem(
        string $first,
        string $second,
        string $key,
        mixed $value,
        CarbonImmutable $effectiveFrom,
        SettingsService $settings,
        Closure $broken,
    ): ?string {
        $savingFirst = $key === $first;
        $other = $savingFirst ? $second : $first;

        foreach ($settings->valuesFrom($other, $effectiveFrom) as $found) {
            $problem = $savingFirst ? $broken($value, $found['value']) : $broken($found['value'], $value);
            if ($problem !== null) {
                return $problem.self::where($other, $found, $effectiveFrom);
            }
        }

        return null;
    }

    /**
     * Names the other value when it is not simply the global one in force: an override or a scheduled value.
     *
     * @param  array{scope: string, from: CarbonImmutable, value: mixed}  $found
     */
    public static function where(string $other, array $found, CarbonImmutable $effectiveFrom): string
    {
        $later = $found['from']->greaterThan($effectiveFrom);
        if ($found['scope'] === 'global' && ! $later) {
            return '';
        }

        return " (against {$other} at {$found['scope']}".($later ? ', from '.$found['from']->toIso8601ZuluString() : '').')';
    }
}
