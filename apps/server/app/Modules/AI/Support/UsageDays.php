<?php

declare(strict_types=1);

namespace App\Modules\AI\Support;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\AI\Client\ServiceUsage;
use App\Modules\AI\Models\AiJob;
use Illuminate\Support\Facades\DB;

/** What the AI used on each Dhaka day (`ai_usage_days`): numbers only, no person. The budget of a day is held against it. */
final class UsageDays
{
    public function __construct(private readonly SettingsService $settings, private readonly Clock $clock) {}

    /** In the transaction that ends the job, as its last write (lock order of plan-WP-20). */
    public function count(AiJob $job, ?ServiceUsage $usage, bool $hasFailed): void
    {
        $now = $this->clock->now();
        DB::statement(<<<'SQL'
            INSERT INTO ai_usage_days AS u (day, capability, vendor_id, jobs, failed, audio_seconds, input_tokens, output_tokens, cost_usd_micros, created_at, updated_at)
            VALUES (?, ?, ?, 1, ?, ?, ?, ?, ?, ?, ?)
            ON CONFLICT (day, capability, vendor_id) DO UPDATE SET jobs = u.jobs + 1, failed = u.failed + excluded.failed,
                audio_seconds = u.audio_seconds + excluded.audio_seconds, input_tokens = u.input_tokens + excluded.input_tokens,
                output_tokens = u.output_tokens + excluded.output_tokens, cost_usd_micros = u.cost_usd_micros + excluded.cost_usd_micros,
                updated_at = excluded.updated_at
            SQL, [DhakaTime::date($now), $job->capability, $job->vendor_id, (int) $hasFailed, $usage->audioSeconds ?? 0,
            $usage->inputTokens ?? 0, $usage->outputTokens ?? 0, $usage->costUsdMicros ?? 0, $now, $now]);
    }

    /** Is the money of today spent? The limit is one number, for each capability alone (spec/08). What already runs may go over it by as many tasks as there are workers. */
    public function isSpent(string $capability): bool
    {
        $budgets = $this->settings->fresh('ai.daily_budget_usd_micros');
        $budget = is_array($budgets) ? ($budgets['default'] ?? 0) : 0;
        $spent = DB::table('ai_usage_days')->where('day', DhakaTime::date($this->clock->now()))->where('capability', $capability)->sum('cost_usd_micros');

        return (int) $spent >= $budget;
    }
}
