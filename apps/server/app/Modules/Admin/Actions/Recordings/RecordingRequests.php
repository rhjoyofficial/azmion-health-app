<?php

declare(strict_types=1);

namespace App\Modules\Admin\Actions\Recordings;

use App\Core\Audit\AuditLogger;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Support\SensitiveAction;
use App\Modules\Admin\Models\RecordingRequest;
use App\Modules\Admin\Support\PatientOfConsult;
use App\Modules\Admin\Support\RequestNotices;
use App\Modules\Admin\Support\ReviewRefused;
use App\Modules\Calls\Contracts\OwnConsults;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * A recording that can no longer be watched is asked for (FR-ADM-05, plan-WP-16 decision 36): the patient's side writes why, a medical
 * lead or an admin decides, operations deliver. Delivered means a new window on the same page, never a file; it closes by itself. One
 * request for a recording at a time. Whoever asks, whoever decides and whoever delivers are three people, neither of the last two stands on
 * a side of the consult (OwnConsults), and both give their PIN again.
 */
final class RecordingRequests
{
    public function __construct(
        private readonly RequestNotices $notices,
        private readonly OwnConsults $own,
        private readonly SensitiveAction $sensitive,
        private readonly SettingsService $settings,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /** The caller has asked MayWatch that this person stands on the patient's side and that the window is over. */
    public function ask(User $user, string $recordingId, string $why): RecordingRequest
    {
        try {
            return DB::transaction(function () use ($user, $recordingId, $why): RecordingRequest {
                if (PatientOfConsult::isErased((string) DB::table('recordings')->where('id', $recordingId)->value('consult_id'))) {
                    throw new ReviewRefused('already_decided');
                }
                $request = RecordingRequest::query()->create(['recording_id' => $recordingId, 'requested_by' => $user->id, 'requester_kind' => 'patient', 'reason_enc' => $why, 'status' => 'requested']);
                $this->audit->audit('recording_request.made', $request, after: ['status' => 'requested']);

                return $request;
            });
        } catch (UniqueConstraintViolationException) {
            throw new ReviewRefused('request_open');
        }
    }

    public function decide(User $staff, string $requestId, bool $isYes, string $reason): RecordingRequest
    {
        return $this->change($staff, $requestId, function (RecordingRequest $request) use ($staff, $isYes, $reason): void {
            $this->assertIs($request, 'requested');
            $request->forceFill(['status' => $isYes ? 'approved' : 'rejected', 'approved_by' => $isYes ? $staff->id : null, 'decision_reason' => $reason])->save();
            // The words stand on the request alone: a deletion of the patient takes them there, and never from the audit trail.
            $this->audit->audit($isYes ? 'recording_request.approved' : 'recording_request.rejected', $request, ['status' => 'requested'], ['status' => $request->status]);
            if (! $isYes) {
                $this->notices->answered($request, null);
            }
        });
    }

    public function deliver(User $staff, string $requestId): RecordingRequest
    {
        return $this->change($staff, $requestId, function (RecordingRequest $request) use ($staff): void {
            $this->assertIs($request, 'approved');
            if ($request->approved_by === $staff->id) {
                throw new ReviewRefused('second_person', 403);
            }
            $now = $this->clock->now();
            $request->forceFill(['status' => 'delivered', 'delivery_method' => 'stream_link', 'delivered_at' => $now, 'delivered_by' => $staff->id])->save();
            $this->audit->audit('recording_request.delivered', $request, ['status' => 'approved'], ['status' => 'delivered']);
            $this->notices->answered($request, $now->addDays($this->settings->int('recordings.request_days')));
        });
    }

    /** Windows that are over, every hour. */
    public function closeOld(): int
    {
        $now = $this->clock->now();

        return RecordingRequest::query()->where('status', 'delivered')->where('delivered_at', '<=', $now->subDays($this->settings->int('recordings.request_days')))
            ->update(['status' => 'closed', 'closed_at' => $now, 'updated_at' => $now]);
    }

    /** @param  callable(RecordingRequest): void  $change */
    private function change(User $staff, string $requestId, callable $change): RecordingRequest
    {
        $this->sensitive->check($staff);

        $changed = DB::transaction(function () use ($staff, $requestId, $change): ?RecordingRequest {
            $consultId = (string) DB::table('recordings')->where('id', RecordingRequest::query()->whereKey($requestId)->valueOrFail('recording_id'))->value('consult_id');
            $isErased = PatientOfConsult::isErased($consultId);
            $request = RecordingRequest::query()->whereKey($requestId)->lockForUpdate()->firstOrFail();
            if ($request->requested_by === $staff->id || $this->own->isOwn($staff, $consultId)) {
                throw new ReviewRefused('own_request', 403);
            }
            if ($isErased) {
                $this->closeForErased($request);

                return null;
            }
            $change($request);

            return $request;
        }, 3);

        // It is closed by now, and that stays.
        return $changed ?? throw new ReviewRefused('already_decided');
    }

    /** The patient's data is deleted: no word is written, and the recording is not kept for a request that nobody can use. */
    private function closeForErased(RecordingRequest $request): void
    {
        $before = $request->status;
        $isAsked = $before === 'requested';
        if (! $isAsked && ! in_array($before, ['approved', 'delivered'], true)) {
            return;
        }
        $request->forceFill(['reason_enc' => null, 'decision_reason' => null, 'status' => $isAsked ? 'rejected' : 'closed', 'closed_at' => $isAsked ? null : $this->clock->now()])->save();
        $this->audit->audit('recording_request.closed', $request, ['status' => $before], ['status' => $request->status]);
    }

    /** @param  'requested'|'approved'  $status */
    private function assertIs(RecordingRequest $request, string $status): void
    {
        if ($request->status !== $status) {
            throw new ReviewRefused('already_decided');
        }
    }
}
