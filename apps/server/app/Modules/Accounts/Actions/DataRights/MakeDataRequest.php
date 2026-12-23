<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\DataRights;

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AccessLogger;
use App\Core\Audit\AuditLogger;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Jobs\ExportDataJob;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AccountNotices;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\AskerRight;
use App\Modules\Accounts\Support\DataRequests;
use App\Modules\Accounts\Support\DeletionNotices;
use App\Modules\Accounts\Support\ExportJobs;
use App\Modules\Accounts\Support\LostRequests;
use App\Modules\Accounts\Support\SensitiveAction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * A person, or a family manager for a dependant, asks for an export, a correction or a deletion (plan-WP-08 decision
 * 29; FR-ACC-11, FL-31). An export and a deletion need a fresh step-up and wait out the PIN-reset cool-off (decision
 * 46, C-16); a correction does not. One transaction under the person row lock: one open export and one open deletion
 * per person, so a second ask gets the open one back and writes nothing. An export also gets its `export_jobs` row and
 * the job, queued once the transaction has committed (decision 30). The other managers of a dependant hear of a deletion,
 * for each of them can cancel it alone (decision 51).
 */
final class MakeDataRequest
{
    public function __construct(
        private readonly DataRequests $requests,
        private readonly LostRequests $lost,
        private readonly SensitiveAction $sensitive,
        private readonly ExportJobs $exports,
        private readonly SettingsService $settings,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
        private readonly AccessLogger $accessLog,
        private readonly DeletionNotices $deletionNotices,
    ) {}

    /**
     * @param  'export'|'correction'|'deletion'  $type
     * @param  string|null  $details  what is wrong, in the asker's words (a correction); never logged or audited
     * @param  'request'|'consent_withdrawal'  $origin  asked on the page, or born from a tick-1 withdrawal (decision 24): the
     *                                                  withdrawal calls this inside its own transaction, so both stand or fall
     * @return array{0: DataRightsRequest, 1: bool} the request, and whether this call made it
     */
    public function handle(User $actor, string $personId, string $type, ?string $details = null, string $origin = 'request'): array
    {
        $this->requests->authorize($actor, $personId, $type);
        if ($type !== 'correction') {
            $this->sensitive->check($actor);
        }

        return DB::transaction(function () use ($actor, $personId, $type, $details, $origin): array {
            $this->requests->lockPerson($personId);
            $this->requests->authorize($actor, $personId, $type);

            return $this->make($actor, $personId, $type, $origin, $details, null);
        }, 2);
    }

    /**
     * AD-23 "Open a request for a removed dependant" (decisions 35 and 49): the only way to the data rights of a
     * dependant removed longer ago than the restore window, opened by operations with a written reason. Inside the
     * window, and for anybody who was never removed, the family asks for itself, so this refuses.
     *
     * @param  'export'|'correction'|'deletion'  $type
     * @return array{0: DataRightsRequest, 1: bool} the request, and whether this call made it
     */
    public function forRemoved(User $staff, string $personId, string $type, string $reason): array
    {
        Gate::forUser($staff)->authorize('create', DataRightsRequest::class);

        return DB::transaction(function () use ($staff, $personId, $type, $reason): array {
            $person = Person::query()->whereKey($personId)->exists() ? $this->requests->lockPerson($personId) : null;
            if ($person === null || ! $this->requests->isRemovedPastWindow($person)) {
                throw new AccountsProblem('not_a_removed_dependant', 422, 'person_id');
            }
            $made = $this->make($staff, $person->id, $type, 'operations', null, $reason);
            $this->accessLog->log($person->id, $made[0], AccessBasis::StaffPermission);

            return $made;
        }, 2);
    }

    /**
     * Under the person row lock: an open export or deletion of the person is used again (one open at a time), unless the
     * one who asked for it may ask no more: that one is closed, and whoever asks now gets their own. A deletion that was
     * accepted and waits for its date is always given back, never closed here (CR-28). Else a new request
     * with its due day, its audit row and, for an export, its job. Operations hear of what waits for them: a
     * correction or a deletion; an export runs by itself.
     *
     * @param  'export'|'correction'|'deletion'  $type
     * @param  'request'|'consent_withdrawal'|'operations'  $origin
     * @return array{0: DataRightsRequest, 1: bool}
     */
    private function make(User $actor, string $personId, string $type, string $origin, ?string $details, ?string $reason): array
    {
        if (in_array($type, DataRequests::ONE_OPEN, true)) {
            $open = DataRightsRequest::query()->where('person_id', $personId)->where('type', $type)->whereIn('status', DataRequests::LIVE)->lockForUpdate()->first();
            if ($open !== null && ($open->status === 'switched_off' || $this->requests->askerRight($open) !== AskerRight::Lost)) {
                return [$open, false];
            }
            if ($open !== null) {
                $this->lost->close($open, askingNow: $actor);
            }
        }

        $now = $this->clock->now();
        $dueAt = $now->addDays($this->settings->int('data_rights.response_days'));
        $jobId = $type === 'export' ? $this->exports->queue($personId, $actor->id) : null;
        $request = DataRightsRequest::query()->create([
            'person_id' => $personId, 'requested_by' => $actor->id, 'type' => $type, 'status' => 'received', 'origin' => $origin,
            'details_enc' => $type === 'correction' ? $details : null, 'export_job_id' => $jobId,
            'due_at' => $dueAt, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->audit->audit('data_request.created', $request, after: [
            'type' => $type, 'status' => 'received', 'origin' => $origin, 'due_at' => $dueAt->toIso8601ZuluString('microsecond'),
        ], reason: $reason);
        if ($jobId !== null) {
            ExportDataJob::dispatch($jobId)->afterCommit();
        } else {
            foreach (DataRequests::operations() as $staff) {
                if ($staff->id !== $actor->id) {
                    AccountNotices::sendAfterCommit($staff, 'accounts.data_request_new');
                }
            }
            if ($type === 'deletion') {
                $this->deletionNotices->requested($request, $actor);
            }
        }

        return [$request, true];
    }
}
