<?php

declare(strict_types=1);

namespace App\Core\DataRights\Retention;

use App\Core\DataRights\ErasureRun;
use App\Core\DataRights\Retention\Models\RetentionRun;
use App\Core\Logging\ErrorText;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * The nightly deletion (plan-WP-25 decisions 7 to 9). Rule by rule: count, look whether this value was counted before, ask the brake,
 * and only then take the rows, never more than were counted, in small transactions.
 *
 * A rule takes nothing before a run at least twelve hours old has counted with the same value, and no run with another value since: so
 * the first night, and the night after somebody changed the setting, only count. What it would take can be seen for a day.
 */
final readonly class RetentionNight
{
    /** Dhaka, in the schedule and on the page. */
    public const string AT = '02:00';

    private const int AT_ONCE = 200;

    private const int COUNTED_HOURS = 12;

    private const int NO_SIGN_HOURS = 2;

    private const string MOMENT = 'Y-m-d H:i:s.uP';

    public function __construct(
        private RetentionRules $rules,
        private RetentionBrake $brake,
        private SettingsService $settings,
        private Clock $clock,
    ) {}

    /**
     * @param  array<string, int>  $gone  setting => how much the deletion log outside says went by it since the copy a restore came from. A rule that has no
     *                                    more than that to take only does again what was done, so the brake lets it (plan-WP-25 decision 14)
     * @return list<RetentionRun> one for each rule that ran; a rule that another process runs at this moment is left out
     */
    public function run(?string $only = null, bool $countOnly = false, array $gone = []): array
    {
        $runs = [];
        foreach ($this->rules->all() as $key => $rule) {
            if ($only !== null && $key !== $only) {
                continue;
            }
            $run = $this->begin($rule);
            if ($run === null) {
                continue;
            }
            $this->guarded($run, fn () => $this->night($rule, $run, $countOnly, $gone[$rule->setting()] ?? 0));
            $runs[] = $run;
        }

        return $runs;
    }

    /** What an admin released: exactly the rows this run had counted, unless the value is another one by now. */
    public function runReleased(string $runId): void
    {
        $run = RetentionRun::query()->findOrFail($runId);
        $rule = $this->rules->all()[$run->rule] ?? null;
        if ($run->status !== 'stopped' || $run->released_at === null || $rule === null) {
            return;
        }
        if ((string) $this->settings->int($run->setting) !== $run->rule_value) {
            $this->end($run, 'failed', 'new_value');

            return;
        }
        $this->endLost($run->rule);
        $now = $this->clock->now()->format(self::MOMENT);
        $isMine = DB::update("UPDATE retention_runs SET status = 'running', finished_at = NULL, seen_at = ?, updated_at = ?
            WHERE id = ? AND status = 'stopped' AND NOT EXISTS (SELECT 1 FROM retention_runs other WHERE other.rule = retention_runs.rule AND other.status = 'running')", [$now, $now, $run->id]);
        if ($isMine === 1) {
            $run->refresh();
            $this->guarded($run, fn () => $this->sweep($rule, $run, new RetentionTerm($run->setting, (int) $run->rule_value, $run->started_at)));
        }
    }

    private function begin(RetentionRule $rule): ?RetentionRun
    {
        $this->endLost($rule->key());
        $now = $this->clock->now()->format(self::MOMENT);
        $id = strtolower((string) Str::uuid7($this->clock->now()));
        $isMine = DB::table('retention_runs')->insertOrIgnore([
            'id' => $id, 'rule' => $rule->key(), 'setting' => $rule->setting(), 'rule_value' => (string) $this->settings->int($rule->setting()),
            'status' => 'running', 'started_at' => $now, 'seen_at' => $now,
        ]);

        return $isMine === 1 ? RetentionRun::query()->findOrFail($id) : null;
    }

    /** A run that gave no sign for two hours belongs to a process that is dead. */
    private function endLost(string $rule): void
    {
        $now = $this->clock->now();
        RetentionRun::query()->where('rule', $rule)->where('status', 'running')->where('seen_at', '<=', $now->subHours(self::NO_SIGN_HOURS))
            ->update(['status' => 'failed', 'reason' => 'no_sign', 'finished_at' => $now]);
    }

    private function night(RetentionRule $rule, RetentionRun $run, bool $countOnly, int $gone): void
    {
        $term = new RetentionTerm($run->setting, (int) $run->rule_value, $run->started_at);
        $count = $rule->count($term);
        $run->forceFill(['due' => $count->due, 'held' => $count->held, 'total' => $count->total])->save();

        if ($countOnly || ! $this->wasCounted($run)) {
            $this->end($run, 'counted', $countOnly ? 'asked' : 'new_value');

            return;
        }
        $stop = $rule->isBraked() && $count->due > $gone ? $this->brake->stops($count) : null;
        if ($stop !== null) {
            $this->end($run, 'stopped', $stop);
            Log::critical('retention: a rule stopped because too much is due', ['rule' => $run->rule, 'due' => $count->due, 'total' => $count->total, 'run' => $run->id]);

            return;
        }
        $this->sweep($rule, $run, $term);
    }

    private function wasCounted(RetentionRun $run): bool
    {
        $earlier = RetentionRun::query()->where('rule', $run->rule)->whereKeyNot($run->id)->whereIn('status', ['counted', 'done', 'stopped']);
        $other = (clone $earlier)->where(fn ($query) => $query->where('rule_value', '<>', $run->rule_value)->orWhere('setting', '<>', $run->setting))->max('started_at');

        return $earlier->where('rule_value', $run->rule_value)->where('setting', $run->setting)
            ->where('started_at', '<=', $run->started_at->subHours(self::COUNTED_HOURS))
            ->when($other !== null, fn ($query) => $query->where('started_at', '>', $other))->exists();
    }

    private function sweep(RetentionRule $rule, RetentionRun $run, RetentionTerm $term): void
    {
        $erasure = new ErasureRun('retention', $run->setting, $run->rule_value, $run->id);
        $after = null;
        while (($left = $run->due - $run->deleted) > 0) {
            $swept = $rule->sweep($term, $erasure, $after, min(self::AT_ONCE, $left));
            $run->forceFill(['deleted' => $run->deleted + $swept->rows, 'files' => $run->files + $swept->files, 'seen_at' => $this->clock->now()])->save();
            $after = $swept->last;
            if ($after === null) {
                break;
            }
        }
        $rule->finish($term);
        $this->end($run, 'done', null);
    }

    private function guarded(RetentionRun $run, callable $work): void
    {
        try {
            $work();
        } catch (Throwable $failed) {
            // The next rule goes on; what this one took before it broke is written down.
            report($failed);
            Log::critical('retention: a rule failed', ['rule' => $run->rule, 'run' => $run->id, 'error' => ErrorText::message($failed)]);
            $this->end($run, 'failed', 'error');
        }
    }

    private function end(RetentionRun $run, string $status, ?string $reason): void
    {
        $run->forceFill(['status' => $status, 'reason' => $reason, 'finished_at' => $this->clock->now(), 'seen_at' => $this->clock->now()])->save();
        Log::info('retention', $run->only(['rule', 'status', 'reason', 'due', 'held', 'deleted', 'files']));
    }
}
