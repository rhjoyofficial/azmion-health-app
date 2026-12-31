<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\DataRights;

use App\Core\Auth\Contracts\StepUpGate;
use App\Models\User;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AcceptTakenBack;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\DataRequests;
use App\Modules\Accounts\Support\DeletionLocks;
use App\Modules\Accounts\Support\DeletionNotices;
use App\Modules\Accounts\Support\SwitchOn;
use App\Modules\Foundation\Support\AuthProblem;
use Illuminate\Support\Facades\Gate;

/**
 * An admin takes a wrong accept back (plan-WP-08 decision 33): the request is `in_progress` again without its dates (the
 * audit row keeps them), and the login is open again, but one that staff or the owner's link locked stays locked. It can
 * only open an account, never close one, and it moves no date. The person is told that the request itself still stands.
 */
final class UndoDeletionAccept
{
    public const string FIELD = 'undoAccept';

    public function __construct(
        private readonly DataRequests $requests,
        private readonly StepUpGate $stepUp,
        private readonly DeletionLocks $locks,
        private readonly SwitchOn $switchOn,
        private readonly DeletionNotices $notices,
        private readonly AcceptTakenBack $accept,
    ) {}

    /** @param  string  $reason  written, 10 to 300 characters, no name and no number: the history shows it as it is */
    public function handle(User $admin, string $requestId, string $reason): DataRightsRequest
    {
        $found = $this->requests->find($requestId);
        Gate::forUser($admin)->authorize('undoAccept', $found);
        if (! $this->stepUp->isFresh()) {
            throw AuthProblem::stepUpRequired();
        }

        return $this->locks->run($found->person_id, function (Person $person) use ($admin, $found, $reason): DataRightsRequest {
            $request = DataRightsRequest::query()->whereKey($found->id)->lockForUpdate()->firstOrFail();
            Gate::forUser($admin)->authorize('undoAccept', $request);
            if ($request->getAttribute('origin') === DataRequests::RESTORE) {
                throw new AccountsProblem('request_step_not_open', 409, self::FIELD);
            }
            if ($request->status !== 'switched_off') {
                throw new AccountsProblem(AcceptDeletion::notFrom($request), 409, self::FIELD);
            }

            $this->accept->handle($request, $reason);
            $this->switchOn->openLogin($person);
            $this->notices->acceptUndone($request->refresh());

            return $request;
        });
    }
}
