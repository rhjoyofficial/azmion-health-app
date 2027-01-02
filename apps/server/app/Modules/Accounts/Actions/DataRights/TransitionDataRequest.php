<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\DataRights;

use App\Core\Audit\AuditLogger;
use App\Core\Notify\NotificationLink;
use App\Models\User;
use App\Modules\Accounts\Jobs\ExportDataJob;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Support\AccountNotices;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\AskerRight;
use App\Modules\Accounts\Support\DataRequests;
use App\Modules\Accounts\Support\DeletionNotices;
use App\Modules\Accounts\Support\ExportJobs;
use App\Modules\Accounts\Support\LostRequests;
use App\Modules\Accounts\Support\SignedPapers;
use App\Modules\Accounts\Support\SwitchedOff;
use App\Modules\Doctors\Support\ApprovedDoctor;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * What staff do with a data-rights request on AD-23 (plan-WP-08 decisions 29, 32 and 35): take it, move it to its next
 * status with a note and an outcome (and, for a correction, the fixed profile fields), and make a failed export again.
 * Each runs under the person row lock, so it never interleaves with a cancel or a deletion of the same person, and asks
 * the policy again there. A closed request changes no more (409). The outcome is stored encrypted and the patient reads
 * it; the note is for the record of the request and lands in its audit row.
 *
 * Each also asks whether the one who asked still may (DataRequests::askerRight): while their login is locked the request
 * waits (409 `requester_locked`), and while they are switched off too (409 `requester_switched_off`); when the right has
 * ended the request is closed and the step answers 409 `requester_without_right`, with nothing else changed.
 *
 * While the person is switched off (CR-28) nothing here changes, not even a request that waits: 409 `request_switched_off`.
 * It is asked before the right of the asker, who cannot sign in now and has lost nothing.
 *
 * A deletion never closes as `done` here: only RunDeletion may say that, after it has erased. An export has no step at
 * all: its job closes it, and operations only make a failed one again.
 */
final class TransitionDataRequest
{
    /**
     * Next statuses by type and status: the ONE table of the steps staff may take; the form and the page read it. The
     * database trigger holds the outer bound (migration 003060). A deletion gets no `done` here, whatever statuses CR-28
     * adds between `in_progress` and the erasure.
     */
    private const array NEXT = [
        'correction' => ['received' => ['in_progress'], 'in_progress' => ['waiting_patient', 'done', 'refused'], 'waiting_patient' => ['in_progress']],
        'deletion' => ['received' => ['in_progress'], 'in_progress' => ['waiting_patient', 'refused'], 'waiting_patient' => ['in_progress']],
        'export' => [],
    ];

    /** These need words the patient reads: what is asked of them, what was done, or why not. */
    private const array WITH_OUTCOME = ['waiting_patient', 'done', 'refused'];

    public function __construct(
        private readonly DataRequests $requests,
        private readonly LostRequests $lost,
        private readonly ApplyCorrection $correction,
        private readonly DeletionNotices $deletionNotices,
        private readonly ExportJobs $exports,
        private readonly SwitchedOff $switchedOff,
        private readonly AuditLogger $audit,
    ) {}

    /** @return list<string> the statuses staff may move this request to from here */
    public static function next(DataRightsRequest $request): array
    {
        return self::NEXT[$request->type][$request->status] ?? [];
    }

    /** @return list<string> every status the table names as a step, for the validation of the form */
    public static function statuses(): array
    {
        $steps = [];
        foreach (self::NEXT as $byStatus) {
            foreach ($byStatus as $next) {
                $steps = [...$steps, ...$next];
            }
        }

        return array_values(array_unique($steps));
    }

    /**
     * @param  string|null  $note  for the record of the request (its audit row)
     * @param  string|null  $outcome  what the patient reads; needed to wait for the patient, to close, to refuse and with a changed field
     * @param  array<string, string|null>  $fields  the corrected profile fields, column => value; empty when none was changed
     * @param  string|null  $version  the version of the person those fields were typed on
     */
    public function handle(User $staff, string $requestId, string $status, ?string $note = null, ?string $outcome = null, array $fields = [], ?string $version = null): DataRightsRequest
    {
        return $this->locked($staff, $requestId, function (DataRightsRequest $request) use ($staff, $status, $note, $outcome, $fields, $version): void {
            if (! in_array($status, self::next($request), true)) {
                throw new AccountsProblem('request_step_not_open', 422, 'status');
            }
            if ($outcome === null && in_array($status, self::WITH_OUTCOME, true)) {
                throw new AccountsProblem('outcome_required', 422, 'outcome');
            }
            $corrected = [];
            if ($fields !== []) {
                if ($status === 'refused') {
                    throw new AccountsProblem('correction_with_refusal', 422, 'status');
                }
                $corrected = $this->correction->handle($staff, $request, $fields, $version);
                if ($corrected !== [] && $outcome === null) {
                    // A changed record always comes with words for the patient; this undoes the change with the transaction.
                    throw new AccountsProblem('outcome_required', 422, 'outcome');
                }
            }

            $before = $request->status;
            $request->forceFill(['status' => $status, ...($outcome === null ? [] : ['outcome_enc' => $outcome])])->save();
            $this->audit->audit('data_request.updated', $request, before: ['status' => $before],
                after: ['status' => $status, ...($corrected === [] ? [] : ['corrected_fields' => implode(', ', $corrected)])], reason: $note);

            if ($request->type === 'deletion' && $status === 'in_progress') {
                $this->deletionNotices->started($request);
            } else {
                $this->requests->tellRequester($request, $staff);
            }
        }, withFamilies: array_key_exists('birth_date', $fields));
    }

    /** The caller takes the request; the id of another account is never an input (decision 35). */
    public function assignToMe(User $staff, string $requestId): DataRightsRequest
    {
        return $this->locked($staff, $requestId, function (DataRightsRequest $request) use ($staff): void {
            if ($request->assigned_to === $staff->id) {
                return;
            }
            $before = $request->assigned_to;
            $request->forceFill(['assigned_to' => $staff->id])->save();
            $this->audit->audit('data_request.assigned', $request, before: ['assigned_to' => $before], after: ['assigned_to' => $staff->id]);
        });
    }

    /**
     * Operations hand a request about a signed note or prescription to the doctor who signed it (plan-WP-19 decision 27): the number on the
     * paper names the consult, never the id of an account. The doctor answers; the request is in progress from here.
     */
    public function giveToSigner(User $staff, string $requestId, string $number): DataRightsRequest
    {
        return $this->locked($staff, $requestId, function (DataRightsRequest $request) use ($staff, $number): void {
            Gate::forUser($staff)->authorize('create', DataRightsRequest::class);
            $signer = $request->type !== 'correction' ? null : SignedPapers::signerOf($number, $request->person_id);
            $doctor = $signer === null ? null : User::query()->find($signer);
            if ($doctor === null) {
                throw new AccountsProblem('signer_unknown', 422, 'doctor_of');
            }
            if (ApprovedDoctor::idOf($doctor) === null) {
                throw new AccountsProblem('signer_gone', 409, 'doctor_of');
            }
            $before = ['assigned_to' => $request->assigned_to, 'status' => $request->status];
            $after = ['assigned_to' => $doctor->id, 'status' => 'in_progress'];
            if ($before === $after) {
                return;
            }
            $request->forceFill($after)->save();
            $this->audit->audit('data_request.assigned', $request, before: $before, after: $after);
            AccountNotices::sendAfterCommit($doctor, 'accounts.correction_to_answer', link: new NotificationLink('correction', $request->id));
            if ($before['status'] !== 'in_progress') {
                $this->requests->tellRequester($request, $staff);
            }
        });
    }

    /** An export that failed, or stopped for a locked login, goes back to the queue: the same row, so the request keeps one export. */
    public function retryExport(User $staff, string $requestId): DataRightsRequest
    {
        return $this->locked($staff, $requestId, function (DataRightsRequest $request): void {
            $jobId = $request->export_job_id;
            $before = $this->exports->find($jobId)?->status;
            if ($jobId === null || ! $this->exports->requeue($jobId)) {
                throw new AccountsProblem('export_not_failed', 409);
            }
            $this->audit->audit('export.retried', $request, before: ['export_status' => $before], after: ['export_job_id' => $jobId, 'export_status' => 'queued']);
            ExportDataJob::dispatch($jobId)->afterCommit();
        });
    }

    /**
     * @param  Closure(DataRightsRequest): void  $work
     * @param  bool  $withFamilies  the work asks a birth date against the others of every family the person is in
     */
    private function locked(User $staff, string $requestId, Closure $work, bool $withFamilies = false): DataRightsRequest
    {
        $found = $this->requests->find($requestId);
        Gate::forUser($staff)->authorize('update', $found);

        $moved = DB::transaction(function () use ($staff, $found, $work, $withFamilies): ?DataRightsRequest {
            $this->requests->lockPerson($found->person_id, $withFamilies);
            $request = DataRightsRequest::query()->whereKey($found->id)->lockForUpdate()->firstOrFail();
            Gate::forUser($staff)->authorize('update', $request);
            if ($this->switchedOff->isOff($found->person_id)) {
                throw new AccountsProblem('request_switched_off', 409);
            }
            if (! in_array($request->status, DataRequests::OPEN, true)) {
                throw new AccountsProblem('data_request_closed', 409);
            }
            $right = $this->requests->askerRight($request);
            if ($right === AskerRight::Paused) {
                throw new AccountsProblem($this->requests->askerIsSwitchedOff($request) ? 'requester_switched_off' : 'requester_locked', 409);
            }
            if ($right === AskerRight::Lost) {
                $this->lost->close($request);

                return null;
            }
            $work($request);

            return $request->refresh();
        }, 2);

        // Said after the commit: the closing has to stand.
        return $moved ?? throw new AccountsProblem('requester_without_right', 409);
    }
}
