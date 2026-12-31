<?php

declare(strict_types=1);

namespace App\Core\DataRights\Retention;

use App\Core\DataRights\Retention\Models\RetentionRun;
use App\Core\Health\HealthCheck;
use App\Core\Time\Clock;
use RuntimeException;

/**
 * Red when the nightly deletion did not run, when the last run of a rule failed or was stopped and nobody has released it, and when a
 * rule that is not built yet is soon needed (plan-WP-25 decisions 7 and 19). The words go to our log only, never to the caller.
 */
final readonly class RetentionCheck implements HealthCheck
{
    /** A night, and two hours for a late one. */
    private const int HOURS = 26;

    public function __construct(private RetentionRules $rules, private RetentionPlan $plan, private Clock $clock) {}

    public function name(): string
    {
        return 'retention';
    }

    public function run(): void
    {
        $problems = [];
        $since = $this->clock->now()->subHours(self::HOURS);
        foreach (array_keys($this->rules->all()) as $rule) {
            $last = RetentionRun::query()->where('rule', $rule)->orderByDesc('started_at')->first();
            $problems[] = match (true) {
                $last === null || $last->started_at->lessThan($since) => "{$rule} did not run",
                $last->status === 'failed' => "{$rule} failed",
                $last->status === 'stopped' && $last->released_at === null => "{$rule} was stopped",
                default => null,
            };
        }
        foreach ($this->plan->comesDue($this->clock->now()) as $setting) {
            $problems[] = "{$setting} comes due and nothing deletes it";
        }
        $problems = array_filter($problems);
        if ($problems !== []) {
            throw new RuntimeException('retention: '.implode(', ', $problems));
        }
    }
}
