<?php

declare(strict_types=1);

namespace App\Modules\Admin\Actions\Emergency;

use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Admin\Actions\Incidents\ReportIncident;
use App\Modules\Admin\Support\IncidentKind;
use App\Modules\Admin\Support\IncidentSeverity;
use App\Modules\Admin\Support\ReviewRefused;
use App\Modules\Foundation\Support\EmergencyOutcome;
use App\Modules\Foundation\Support\EmergencyReviews;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * An admin or the medical lead has looked at an emergency access (plan-WP-19 decision 23): once, after the window has ended, and never at one
 * that they opened themselves, with any login of the same phone. What must be looked into becomes an incident in the same transaction.
 */
final class ReviewEmergencyAccess
{
    public const int NOTE_MIN = ReportIncident::WORDS_MIN;

    public const int NOTE_MAX = ReportIncident::WORDS_MAX;

    public function __construct(private readonly EmergencyReviews $reviews, private readonly ReportIncident $report, private readonly Clock $clock) {}

    /**
     * @throws AuthorizationException without the key
     * @throws NotFoundHttpException
     * @throws ReviewRefused emergency_note, emergency_severity (422), emergency_own (403), emergency_still_open, emergency_reviewed (409), and what ReportIncident refuses
     */
    public function handle(User $reviewer, string $accessId, EmergencyOutcome $outcome, ?string $note, ?IncidentSeverity $severity): void
    {
        Gate::forUser($reviewer)->authorize(EmergencyReviews::REVIEW);
        $note = trim((string) $note);
        if (($outcome !== EmergencyOutcome::Justified || $note !== '') && (mb_strlen($note) < self::NOTE_MIN || mb_strlen($note) > self::NOTE_MAX)) {
            throw new ReviewRefused('emergency_note', 422, 'note');
        }
        if ($outcome === EmergencyOutcome::NeedsFollowup && $severity === null) {
            throw new ReviewRefused('emergency_severity', 422, 'severity');
        }
        DB::transaction(function () use ($reviewer, $accessId, $outcome, $note, $severity): void {
            $case = $this->reviews->hold(strtolower($accessId)) ?? throw new NotFoundHttpException;
            match (true) {
                $this->reviews->isOwn($reviewer, $case->userId) => throw new ReviewRefused('emergency_own', 403),
                $case->isReviewed => throw new ReviewRefused('emergency_reviewed', 409),
                $case->expiresAt->greaterThan($this->clock->now()) => throw new ReviewRefused('emergency_still_open', 409),
                default => null,
            };
            $incident = $outcome !== EmergencyOutcome::NeedsFollowup || $severity === null ? null
                : $this->report->onPerson($reviewer, IncidentKind::EmergencyAccess, $severity, $note, $case->personId);
            $this->reviews->write($reviewer, $case->id, $outcome, $note === '' ? null : $note, $incident?->number);
        }, 3);
    }
}
