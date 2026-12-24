<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\DataRights;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\DataRequests;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Accounts\Support\SwitchedOff;
use Illuminate\Support\Facades\DB;

/**
 * Stops an open request (plan-WP-08 decision 29): whoever may ask for that person may cancel, from every open status,
 * with no step-up (stopping a deletion must be easy). It takes the person row lock first, the one a deletion run takes,
 * so a cancel and a run never interleave: whichever commits first wins and the other is refused. A closed request
 * answers 409 `data_request_closed`. While a dependant is switched off (CR-28) nothing about them is cancelled: whoever may
 * keep the record reads 409 `request_switched_off`, and "Keep" is the way.
 */
final class CancelDataRequest
{
    public function __construct(
        private readonly DataRequests $requests,
        private readonly PersonGuard $guard,
        private readonly SwitchedOff $switchedOff,
        private readonly AuditLogger $audit,
    ) {}

    public function handle(User $actor, string $requestId): DataRightsRequest
    {
        $found = $this->requests->find($requestId);
        $this->mayCancel($actor, $found);

        return DB::transaction(function () use ($actor, $found): DataRightsRequest {
            $this->requests->lockPerson($found->person_id);
            $this->mayCancel($actor, $found);
            $request = DataRightsRequest::query()->whereKey($found->id)->lockForUpdate()->firstOrFail();
            if (! in_array($request->status, DataRequests::OPEN, true)) {
                throw new AccountsProblem('data_request_closed', 409);
            }

            $before = $request->status;
            $request->forceFill(['status' => 'cancelled'])->save();
            $this->audit->audit('data_request.cancelled', $request, before: ['status' => $before], after: ['status' => 'cancelled']);
            $this->requests->tellRequester($request, $actor);

            return $request->refresh();
        }, 2);
    }

    /** Asked before the locks for the quick answer, and again under them. */
    private function mayCancel(User $actor, DataRightsRequest $request): void
    {
        if ($this->switchedOff->isOff($request->person_id)) {
            // The person themself only in the moment of the accept, which signs them out.
            if (! Person::query()->whereKey($request->person_id)->where('user_id', $actor->id)->exists()) {
                $this->guard->authorize($actor, $request->person_id, Scope::SwitchedOffRecord);
            }
            throw new AccountsProblem('request_switched_off', 409);
        }
        $this->requests->authorize($actor, $request->person_id, $request->type);
    }
}
