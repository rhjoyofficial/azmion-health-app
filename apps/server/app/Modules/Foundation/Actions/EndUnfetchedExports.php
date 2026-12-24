<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Modules\Foundation\Models\ExportJob;
use Carbon\CarbonImmutable;

/**
 * For other modules (Accounts' way back after a wrong move, plan-WP-08 decision 37 point 8): ends the "my data" exports an
 * account asked for since $since that wait, or lie ready and were never downloaded, each with its audit row. In the caller's
 * transaction. The data request an export belongs to is the caller's: it gets the ids.
 */
final class EndUnfetchedExports
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /** @return list<string> the ids of the exports ended */
    public function handle(string $userId, CarbonImmutable $since, string $reason): array
    {
        $jobs = ExportJob::query()->where('requested_by', $userId)->where('kind', 'my_data')->where('created_at', '>=', $since->format('Y-m-d H:i:s.uP'))
            ->whereIn('status', ['queued', 'running', 'ready'])->where('download_count', 0)->orderBy('id')->lockForUpdate()->get();
        $ended = [];
        foreach ($jobs as $job) {
            $before = $job->status;
            $job->forceFill(['status' => 'expired', 'updated_at' => $this->clock->now()])->save();
            $this->audit->audit('export.ended', $job, before: ['status' => $before], after: ['status' => 'expired'], reason: $reason);
            $ended[] = $job->id;
        }

        return $ended;
    }
}
