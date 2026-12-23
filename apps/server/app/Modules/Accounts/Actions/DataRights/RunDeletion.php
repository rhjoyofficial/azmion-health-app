<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\DataRights;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\Erasure\DeletionLocks;
use App\Modules\Accounts\Support\Erasure\DeletionStops;
use App\Modules\Accounts\Support\Erasure\LastNotice;

/**
 * The end of a deletion (plan-WP-08 decision 33). A system Action: only EraseDuePersonJob calls it, no route leads here.
 *
 * Under the locks of DeletionLocks it reads everything again, and any doubt ends without an erasure: a request that waits
 * no longer, is stopped or is not due yet is left as it is; a last notice that no longer counts is taken off, so that the
 * next run sends a new one with full days; whatever stands in the way marks the request and nothing else. It never cancels
 * a request and never opens a login.
 */
final class RunDeletion
{
    /** The database asks for the same three days (003090); `erase_after` leaves seven. */
    private const int DAYS_AFTER_NOTICE = 3;

    public function __construct(
        private readonly DeletionLocks $locks,
        private readonly LastNotice $lastNotice,
        private readonly DeletionStops $stops,
        private readonly EraseAccount $account,
        private readonly EraseDependant $dependant,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    public function handle(string $requestId): void
    {
        $this->locks->transaction(function () use ($requestId): void {
            $request = $this->locks->take($requestId);
            if ($request === null || $request->stopped_at !== null || ! $this->isDue($request)) {
                return;
            }
            $person = Person::query()->findOrFail($request->person_id);
            if (! $this->lastNotice->counts($request, $person)) {
                $before = $request->last_notice_at?->toIso8601ZuluString('microsecond');
                $request->forceFill(['last_notice_at' => null, 'last_notice_to' => null])->save();
                // Without this row the trail would show two notices and no reason for the second.
                $this->audit->audit('deletion.last_notice_void', $request, before: ['last_notice_at' => $before], after: ['last_notice_at' => null]);

                return;
            }
            $stop = $this->stops->atEnd($request);
            if ($stop !== null) {
                if ($stop->stoppedBy !== null) {
                    $this->stops->stop($request, $stop->stoppedBy);
                }

                return;
            }

            $person->user_id === null ? $this->dependant->handle($request) : $this->account->handle($request);
            // From the Clock: the trigger's own now() would break `closed_at >= erase_after` under a moved clock.
            $request->forceFill(['status' => 'done', 'closed_at' => $this->clock->now()])->save();
        });
    }

    private function isDue(DataRightsRequest $request): bool
    {
        $now = $this->clock->now();

        return $request->last_notice_at !== null && $request->erase_after !== null
            && $now->greaterThan($request->erase_after)
            && $now->greaterThanOrEqualTo($request->last_notice_at->addDays(self::DAYS_AFTER_NOTICE));
    }
}
