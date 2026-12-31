<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\DataRights\Retention\Models\RetentionRun;
use App\Core\Settings\Contracts\StepUpGate;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Foundation\Jobs\RunReleasedRetentionJob;
use App\Modules\Foundation\Support\AccessProblem;
use App\Modules\Foundation\Support\AuthProblem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * An admin has looked at what the brake stopped and lets it go on (plan-WP-25 decision 9). It opens this one run only: the rows it had
 * counted, with the value it had counted them with. The deletion itself runs in the queue.
 */
final readonly class ReleaseRetentionRun
{
    public const string KEY = 'foundation.backups.read_status';

    public function __construct(private StepUpGate $stepUp, private AuditLogger $audit, private Clock $clock) {}

    /** @throws AccessProblem run_not_stopped (409): somebody released it before, or it never was stopped */
    public function handle(User $admin, string $runId, string $reason): RetentionRun
    {
        Gate::forUser($admin)->authorize(self::KEY);
        if (! $this->stepUp->isFresh()) {
            throw AuthProblem::stepUpRequired();
        }

        return DB::transaction(function () use ($admin, $runId, $reason): RetentionRun {
            $run = RetentionRun::query()->whereKey($runId)->lockForUpdate()->firstOrFail();
            if ($run->status !== 'stopped' || $run->released_at !== null) {
                throw new AccessProblem('run_not_stopped', 409);
            }
            $now = $this->clock->now();
            $run->forceFill(['released_by' => $admin->id, 'released_at' => $now, 'release_reason' => trim($reason)])->save();
            $this->audit->audit('retention_run.released', $run, ['released_at' => null], ['released_at' => $now->toIso8601ZuluString('microsecond'), 'due' => $run->due, 'rule' => $run->rule], trim($reason));
            RunReleasedRetentionJob::dispatch($run->id)->afterCommit();

            return $run;
        }, 2);
    }
}
