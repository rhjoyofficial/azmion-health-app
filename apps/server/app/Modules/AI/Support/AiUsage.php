<?php

declare(strict_types=1);

namespace App\Modules\AI\Support;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * What the AI did and cost, from the counts of the days (plan-WP-20 decision 10): numbers alone, of nobody. The companies ask for
 * dollars; a page shows whole taka, always rounded up.
 */
final class AiUsage
{
    private const int MICROS = 1_000_000;

    public function __construct(private readonly SettingsService $settings, private readonly Clock $clock) {}

    /**
     * @param  CarbonImmutable  $month  its first day
     * @return list<array{capability: string, jobs: int, failed: int, costTaka: int}>
     */
    public function month(CarbonImmutable $month): array
    {
        $rows = DB::table('ai_usage_days')->whereBetween('day', [$month->toDateString(), $month->endOfMonth()->toDateString()])
            ->groupBy('capability')->orderBy('capability')
            ->selectRaw('capability, sum(jobs) AS jobs, sum(failed) AS failed, sum(cost_usd_micros) AS cost')->get();

        return array_values($rows->map(fn (object $row): array => [
            'capability' => (string) $row->capability, 'jobs' => (int) $row->jobs, 'failed' => (int) $row->failed, 'costTaka' => $this->taka((int) $row->cost),
        ])->all());
    }

    /**
     * Today against the limit of a day.
     *
     * @param  list<string>  $capabilities
     * @return list<array{capability: string, spentTaka: int, budgetTaka: int, isReached: bool}>
     */
    public function today(array $capabilities): array
    {
        $budget = (int) ($this->settings->json('ai.daily_budget_usd_micros')['default'] ?? 0);
        $spent = DB::table('ai_usage_days')->where('day', DhakaTime::date($this->clock->now()))->whereIn('capability', $capabilities)
            ->groupBy('capability')->selectRaw('capability, sum(cost_usd_micros) AS cost')->pluck('cost', 'capability');

        return array_map(function (string $capability) use ($budget, $spent): array {
            $cost = (int) ($spent[$capability] ?? 0);

            return ['capability' => $capability, 'spentTaka' => $this->taka($cost), 'budgetTaka' => $this->taka($budget), 'isReached' => $cost >= $budget];
        }, $capabilities);
    }

    /** `ai.usd_to_bdt_rate` is in paisa for one dollar. */
    private function taka(int $micros): int
    {
        return intdiv($micros * $this->settings->int('ai.usd_to_bdt_rate') + 100 * self::MICROS - 1, 100 * self::MICROS);
    }
}
