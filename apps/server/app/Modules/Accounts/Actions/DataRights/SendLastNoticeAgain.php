<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\DataRights;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\DataRequests;
use App\Modules\Accounts\Support\DeletionLocks;
use App\Modules\Accounts\Support\Erasure\DeletionStops;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\StepUpGate;
use Illuminate\Support\Facades\Gate;

/**
 * The last notice of a deletion after a restore failed three times (plan-WP-25, two points out of 25a-2). Nobody can take that deletion back, so the
 * way of the others (undo the accept, accept again) is shut, and without this the request would wait for ever. An admin who repaired the cause lets
 * one more try go out with the next run. When that fails too, the request stops again and staff hear it. No day moves here.
 */
final readonly class SendLastNoticeAgain
{
    public const string FIELD = 'noticeAgain';

    public function __construct(private DataRequests $requests, private StepUpGate $stepUp, private DeletionLocks $locks, private AuditLogger $audit) {}

    public static function isOpenFor(DataRightsRequest $request): bool
    {
        return $request->status === 'switched_off' && $request->stopped_by === DeletionStops::NOTICE_FAILED && $request->getAttribute('origin') === DataRequests::RESTORE;
    }

    /** @param  string  $reason  written, 10 to 300 characters, no name and no number: the history shows it as it is */
    public function handle(User $admin, string $requestId, string $reason): DataRightsRequest
    {
        $found = $this->requests->find($requestId);
        Gate::forUser($admin)->authorize('noticeAgain', $found);
        if (! $this->stepUp->isFresh()) {
            throw AuthProblem::stepUpRequired();
        }

        return $this->locks->run($found->person_id, function () use ($admin, $found, $reason): DataRightsRequest {
            $request = DataRightsRequest::query()->whereKey($found->id)->lockForUpdate()->firstOrFail();
            Gate::forUser($admin)->authorize('noticeAgain', $request);
            if (! self::isOpenFor($request)) {
                throw new AccountsProblem('request_step_not_open', 409, self::FIELD);
            }
            $before = ['stopped_by' => $request->stopped_by, 'stopped_at' => $request->stopped_at?->toIso8601ZuluString('microsecond')];
            $request->forceFill(['stopped_at' => null, 'stopped_by' => null])->save();
            $this->audit->audit('deletion.resumed', $request, before: $before, after: ['stopped_by' => null, 'stopped_at' => null], reason: $reason);

            return $request;
        });
    }
}
