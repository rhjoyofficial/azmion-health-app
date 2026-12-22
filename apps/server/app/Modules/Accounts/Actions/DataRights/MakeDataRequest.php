<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\DataRights;

use App\Core\Audit\AuditLogger;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Jobs\ExportDataJob;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Support\DataRequests;
use App\Modules\Accounts\Support\ExportJobs;
use App\Modules\Accounts\Support\SensitiveAction;
use Illuminate\Support\Facades\DB;

/**
 * A person, or a family manager for a dependant, asks for an export, a correction or a deletion (plan-WP-08 decision
 * 29; FR-ACC-11, FL-31). An export and a deletion need a fresh step-up and wait out the PIN-reset cool-off (decision
 * 46, C-16); a correction does not. One transaction under the person row lock: one open export and one open deletion
 * per person, so a second ask gets the open one back and writes nothing. An export also gets its `export_jobs` row and
 * the job, queued once the transaction has committed (decision 30).
 */
final class MakeDataRequest
{
    public function __construct(
        private readonly DataRequests $requests,
        private readonly SensitiveAction $sensitive,
        private readonly ExportJobs $exports,
        private readonly SettingsService $settings,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  'export'|'correction'|'deletion'  $type
     * @param  string|null  $details  what is wrong, in the asker's words (a correction); never logged or audited
     * @return array{0: DataRightsRequest, 1: bool} the request, and whether this call made it
     */
    public function handle(User $actor, string $personId, string $type, ?string $details = null): array
    {
        $this->requests->authorize($actor, $personId, $type);
        if ($type !== 'correction') {
            $this->sensitive->check($actor);
        }

        return DB::transaction(function () use ($actor, $personId, $type, $details): array {
            $this->requests->lockPerson($personId);
            $this->requests->authorize($actor, $personId, $type);

            if (in_array($type, DataRequests::ONE_OPEN, true)) {
                $open = DataRightsRequest::query()->where('person_id', $personId)->where('type', $type)->whereIn('status', DataRequests::OPEN)->first();
                if ($open !== null) {
                    return [$open, false];
                }
            }

            $now = $this->clock->now();
            $dueAt = $now->addDays($this->settings->int('data_rights.response_days'));
            $jobId = $type === 'export' ? $this->exports->queue($personId, $actor->id) : null;
            $request = DataRightsRequest::query()->create([
                'person_id' => $personId, 'requested_by' => $actor->id, 'type' => $type, 'status' => 'received', 'origin' => 'request',
                'details_enc' => $type === 'correction' ? $details : null, 'export_job_id' => $jobId,
                'due_at' => $dueAt, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->audit->audit('data_request.created', $request, after: [
                'type' => $type, 'status' => 'received', 'origin' => 'request', 'due_at' => $dueAt->toIso8601ZuluString('microsecond'),
            ]);
            if ($jobId !== null) {
                ExportDataJob::dispatch($jobId)->afterCommit();
            }

            return [$request, true];
        }, 2);
    }
}
