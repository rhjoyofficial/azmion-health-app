<?php

declare(strict_types=1);

namespace App\Modules\Admin\Actions\Quality;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Modules\Admin\Models\QualityReview;
use App\Modules\Admin\Support\MedicalLeads;
use App\Modules\Calls\Contracts\OwnConsults;
use Illuminate\Support\Facades\DB;

/**
 * An open review whose medical lead may not judge it any more goes to another one (plan-WP-16 decision 38): the lead has come to a side of
 * the consult, or is no medical lead now. With nobody left it waits without a name, and every night it is asked again.
 */
final class PassReviewOn
{
    public function __construct(
        private readonly MedicalLeads $leads,
        private readonly OwnConsults $own,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    public function all(): void
    {
        QualityReview::query()->where('status', 'assigned')->orderBy('id')->pluck('id')->each(fn (string $id) => $this->one($id));
    }

    public function one(string $reviewId): void
    {
        DB::transaction(function () use ($reviewId): void {
            $review = QualityReview::query()->whereKey($reviewId)->lockForUpdate()->firstOrFail();
            $leads = MedicalLeads::all();
            $now = $review->reviewer_id === null ? null : ($leads[$review->reviewer_id] ?? null);
            if ($review->status !== 'assigned' || ($now !== null && ! $this->own->isOwn($now, $review->consult_id))) {
                return;
            }
            $before = $review->reviewer_id;
            $next = $this->leads->nextFor($review->consult_id, $leads, MedicalLeads::open());
            if ($next === $before) {
                return;
            }
            $review->forceFill(['reviewer_id' => $next, ...($next === null ? [] : ['assigned_at' => $this->clock->now()])])->save();
            $this->audit->audit('quality_review.passed_on', $review, ['reviewer_id' => $before], ['reviewer_id' => $next]);
        }, 3);
    }
}
