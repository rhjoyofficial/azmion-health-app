<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Core\Desk\DeskCount;
use App\Core\Desk\DeskLine;
use App\Core\Desk\DeskWork;
use App\Models\User;
use App\Modules\Admin\Models\QualityReview;
use App\Modules\Admin\Models\RecordingRequest;

/** Requests to see an old recording, and the own quality reviews. */
final readonly class AdminDesk implements DeskWork
{
    public function __construct(private DeskCount $count) {}

    public function linesFor(User $staff): array
    {
        // Who decides sees what was asked; who hands it over sees what was allowed.
        $states = array_keys(array_filter(['requested' => $staff->can(RecordingOffice::DECIDE), 'approved' => $staff->can(RecordingOffice::DELIVER)]));

        return [
            ...($states === [] ? [] : ['recording_requests' => fn (): ?DeskLine => $this->count->since(RecordingRequest::query()->whereIn('status', $states), 'created_at',
                '/admin/recording-requests'.(count($states) === 1 ? "?filter[status]={$states[0]}" : ''))]),
            ...($staff->can(RecordingOffice::REVIEW) ? ['quality_reviews' => fn (): ?DeskLine => $this->count->since(
                QualityReview::query()->where('reviewer_id', $staff->id)->where('status', 'assigned'), 'assigned_at', '/admin/quality-reviews?filter[status]=assigned')] : []),
        ];
    }
}
