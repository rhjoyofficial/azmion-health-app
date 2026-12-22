<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\DataRights;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\DataRequests;
use Illuminate\Support\Facades\DB;

/**
 * Stops an open request (plan-WP-08 decision 29): whoever may ask for that person may cancel, from every open status,
 * with no step-up (stopping a deletion must be easy). It takes the person row lock first, the one a deletion run takes,
 * so a cancel and a run never interleave: whichever commits first wins and the other is refused. A closed request
 * answers 409 `data_request_closed`.
 */
final class CancelDataRequest
{
    public function __construct(private readonly DataRequests $requests, private readonly AuditLogger $audit) {}

    public function handle(User $actor, string $requestId): DataRightsRequest
    {
        $found = $this->requests->findFor($actor, $requestId);

        return DB::transaction(function () use ($actor, $found): DataRightsRequest {
            $this->requests->lockPerson($found->person_id);
            $this->requests->authorize($actor, $found->person_id, $found->type);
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
}
