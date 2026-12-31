<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\DataRights;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\DataRequests;
use App\Modules\Accounts\Support\DeletionLocks;
use App\Modules\Accounts\Support\DeletionNotices;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\Scope;

/**
 * "Keep the record of {name}" (plan-WP-08 decision 51, CR-28): ends an accepted deletion of a dependant. Any managing adult
 * may, alone, without a step-up and also against the one who asked, until the record is gone. Nothing of the record was
 * touched by the accept, so ending the request is all it takes. Every manager hears it.
 *
 * Somebody who manages the dependant and presses on an old page reads what happened (409); everybody else gets 404.
 */
final class KeepDependant
{
    public function __construct(
        private readonly DataRequests $requests,
        private readonly PersonGuard $guard,
        private readonly DeletionLocks $locks,
        private readonly DeletionNotices $notices,
        private readonly AuditLogger $audit,
    ) {}

    public function handle(User $actor, string $requestId): DataRightsRequest
    {
        $found = $this->requests->find($requestId);
        $this->guard->authorize($actor, $found->person_id, Scope::SwitchedOffRecord, Scope::Manage);

        return $this->locks->run($found->person_id, function (Person $person) use ($actor, $found): DataRightsRequest {
            // The manager may have left the family, or been switched off, while the locks were waited for.
            $this->guard->authorize($actor, $person->id, Scope::SwitchedOffRecord, Scope::Manage);
            $request = DataRightsRequest::query()->whereKey($found->id)->lockForUpdate()->firstOrFail();
            if ($request->getAttribute('origin') === DataRequests::RESTORE) {
                throw new AccountsProblem('request_step_not_open', 409);
            }
            if ($request->status !== 'switched_off') {
                throw new AccountsProblem(in_array($request->status, DataRequests::OPEN, true) ? 'request_step_not_open' : 'data_request_closed', 409);
            }

            $request->forceFill(['status' => 'cancelled'])->save();
            $this->audit->audit('deletion.kept', $request, before: ['status' => 'switched_off'], after: ['status' => 'cancelled', 'person_id' => $person->id]);
            $this->notices->kept($request);

            return $request->refresh();
        }, [$actor->id]);
    }
}
