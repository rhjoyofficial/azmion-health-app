<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\DataRights;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\StepUpGate;
use App\Models\User;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\Person;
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

    /** What an accept, a last notice and a stop leave on a request. */
    private const array CLEARED = [
        'accepted_by' => null, 'switched_off_at' => null, 'erase_after' => null, 'last_notice_at' => null, 'last_notice_to' => null, 'stopped_at' => null, 'stopped_by' => null,
    ];

    public function __construct(
        private readonly DataRequests $requests,
        private readonly StepUpGate $stepUp,
        private readonly DeletionLocks $locks,
        private readonly SwitchOn $switchOn,
        private readonly DeletionNotices $notices,
        private readonly AuditLogger $audit,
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
            if ($request->status !== 'switched_off') {
                throw new AccountsProblem(AcceptDeletion::notFrom($request), 409, self::FIELD);
            }

            $before = [
                'status' => 'switched_off', 'accepted_by' => $request->accepted_by,
                'switched_off_at' => $request->switched_off_at?->toIso8601ZuluString(), 'erase_after' => $request->erase_after?->toIso8601ZuluString(),
                'last_notice_at' => $request->last_notice_at?->toIso8601ZuluString(), 'stopped_at' => $request->stopped_at?->toIso8601ZuluString(), 'stopped_by' => $request->stopped_by,
            ];
            $request->forceFill(['status' => 'in_progress', ...self::CLEARED])->save();
            $this->switchOn->login($person);
            $this->audit->audit('deletion.accept_undone', $request, before: $before, after: ['status' => 'in_progress', 'person_id' => $person->id], reason: $reason);
            $this->notices->acceptUndone($request->refresh());

            return $request;
        });
    }
}
