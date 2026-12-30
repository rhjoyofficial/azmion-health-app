<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Admin\Models\QualityReview;
use App\Modules\Admin\Models\RecordingRequest;
use App\Modules\Calls\Contracts\DeliveredRequest;
use App\Modules\Calls\Contracts\RecordingBasis;
use App\Modules\Calls\Enums\CaseKind;
use App\Modules\Support\Support\OpenComplaints;
use Illuminate\Support\Facades\DB;

/**
 * Which case lets staff into the recording of a consult (plan-WP-16 decision 33): a review handed out to them, a complaint they handle
 * (the Support module says which, plan-WP-15 decision 28), an incident of this consult that is not closed, a request that is approved and
 * waits to be delivered.
 */
final class CasesOfRecordings implements RecordingBasis
{
    public function __construct(private readonly SettingsService $settings, private readonly OpenComplaints $complaints, private readonly Clock $clock) {}

    public function reviewIsOpen(string $consultId): bool
    {
        return QualityReview::query()->where('consult_id', $consultId)->where('status', 'assigned')->exists();
    }

    public function isOpenFor(User $staff, string $consultId, CaseKind $kind, string $caseId): bool
    {
        return match ($kind) {
            CaseKind::QualitySample => QualityReview::query()->whereKey($caseId)->where('consult_id', $consultId)->where('reviewer_id', $staff->id)->where('status', 'assigned')->exists(),
            CaseKind::Complaint => $this->complaints->recordingBasis($staff->id, $consultId, $caseId) === $caseId,
            CaseKind::Incident => DB::table('incidents')->where('id', $caseId)->where('consult_id', $consultId)->where('status', '<>', 'closed')->exists(),
            CaseKind::Request => RecordingRequest::query()->whereKey($caseId)->where('status', 'approved')
                ->whereIn('recording_id', DB::table('recordings')->where('consult_id', $consultId)->select('id'))->exists(),
        };
    }

    public function latestOf(User $user, string $recordingId): ?array
    {
        $request = RecordingRequest::query()->where('recording_id', $recordingId)->where('requested_by', $user->id)->latest('created_at')->first();
        if ($request === null) {
            return null;
        }
        /** @var 'requested'|'approved'|'rejected'|'delivered'|'closed' $status */
        $status = $request->status;

        return ['status' => $status, 'askedAt' => $request->created_at->toIso8601String()];
    }

    public function keeps(string $consultId, string $recordingId): bool
    {
        return $this->reviewIsOpen($consultId)
            || $this->complaints->keepsRecording($consultId)
            || DB::table('incidents')->where('consult_id', $consultId)->where('status', '<>', 'closed')->exists()
            || RecordingRequest::query()->where('recording_id', $recordingId)->whereIn('status', ['requested', 'approved', 'delivered'])->exists();
    }

    public function deliveredTo(string $recordingId): ?DeliveredRequest
    {
        $request = RecordingRequest::query()->where('recording_id', $recordingId)->where('status', 'delivered')->whereNotNull('delivered_at')->first();
        $until = $request?->delivered_at?->addDays($this->settings->int('recordings.request_days'));

        return $request === null || $until === null || $until->lessThanOrEqualTo($this->clock->now()) ? null : new DeliveredRequest($request->id, $until);
    }
}
