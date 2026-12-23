<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support\Erasure;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Support\DeletionChecks;
use App\Modules\Accounts\Support\DeletionNotices;
use App\Modules\Accounts\Support\DeletionStop;
use Carbon\CarbonImmutable;

/**
 * A deletion that cannot go on (plan-WP-08 decision 51, "Stopped"): what stands in its way, the mark on the request, and
 * the end of that mark. A stop never cancels a request and never opens a login. Whoever calls it holds the locks of
 * DeletionLocks and gives the request as it stands under them.
 */
final class DeletionStops
{
    /** Our own fault: three tries ended with an error. Tried again without a new notice. */
    public const string FAILED = 'failed';

    public const string NO_TEXTS = 'sms_unavailable';

    public function __construct(
        private readonly DeletionChecks $checks,
        private readonly FamilySuccessor $successors,
        private readonly DeletionNotices $notices,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /** Null: nothing stands in the way of the last notice. */
    public function atNotice(DataRightsRequest $request): ?DeletionStop
    {
        return $this->checks->atNotice($request) ?? $this->withoutHolder($request);
    }

    /** Null: nothing stands in the way of the erasure. */
    public function atEnd(DataRightsRequest $request): ?DeletionStop
    {
        return $this->checks->atEnd($request) ?? $this->withoutHolder($request);
    }

    /** Marks the request with the word. Staff hear it once for each new word, never again for the same one. */
    public function stop(DataRightsRequest $request, string $word): void
    {
        if ($request->stopped_by === $word) {
            return;
        }
        $before = $request->stopped_by;
        $request->forceFill(['stopped_at' => $this->clock->now(), 'stopped_by' => $word])->save();
        $this->audit->audit('deletion.stopped', $request, before: ['stopped_by' => $before], after: ['stopped_by' => $word]);
        $this->notices->stopped($request);
    }

    /**
     * Looks at a stopped request again: resumed when nothing stands in its way any more, or marked with the word that does
     * now. A resumed one starts with a new notice and full days; only after a fault of ours the notice stays as it was.
     */
    public function lookAgain(DataRightsRequest $request): void
    {
        if ($request->stopped_by === null) {
            return;
        }
        $failed = $request->stopped_by === self::FAILED;
        $stop = $failed ? null : $this->atNotice($request);
        if ($stop !== null) {
            if ($stop->stoppedBy !== null) {
                $this->stop($request, $stop->stoppedBy);
            }

            return;
        }

        $before = ['stopped_by' => $request->stopped_by, 'stopped_at' => self::iso($request->stopped_at)];
        $request->forceFill(['stopped_at' => null, 'stopped_by' => null] + ($failed ? [] : ['last_notice_at' => null, 'last_notice_to' => null]))->save();
        $this->audit->audit('deletion.resumed', $request, before: $before, after: ['stopped_by' => null, 'stopped_at' => null]);
    }

    private function withoutHolder(DataRightsRequest $request): ?DeletionStop
    {
        return $this->successors->isMissingFor($request->person_id) ? new DeletionStop(FamilySuccessor::STOPPED_BY, FamilySuccessor::STOPPED_BY) : null;
    }

    private static function iso(?CarbonImmutable $at): ?string
    {
        return $at?->toIso8601ZuluString('microsecond');
    }
}
