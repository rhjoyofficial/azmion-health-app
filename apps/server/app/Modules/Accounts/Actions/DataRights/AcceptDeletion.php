<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\DataRights;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\StepUpGate;
use App\Core\Time\Clock;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\DataRequests;
use App\Modules\Accounts\Support\DeletionChecks;
use App\Modules\Accounts\Support\DeletionDates;
use App\Modules\Accounts\Support\DeletionLocks;
use App\Modules\Accounts\Support\DeletionNotices;
use App\Modules\Accounts\Support\DeletionRefused;
use App\Modules\Accounts\Support\DeletionStop;
use App\Modules\Foundation\Actions\ConsumeTicket;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\DeviceSessionRevoker;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * An admin accepts a deletion (plan-WP-08 decision 33, CR-28): the person is switched off until `erase_after`, and nothing
 * is erased. In one transaction, under DeletionLocks: the request becomes `switched_off` with its dates; an active login
 * becomes `closed`, and every session, app token, trusted device and open ticket of it ends (the owner's link that locks a
 * stolen account stays). Links, shares, family rows, roles, hidden items, invitations and files are not touched, so whoever
 * comes back finds everything as it was. After the commit the person, or the family of a dependant, hears the date.
 *
 * Refused, with nothing written: the caller is no admin with this key, has no fresh step-up or did not type the characters
 * of this request; the request is not `received` or `in_progress`; or DeletionChecks finds a reason. One refusal does
 * write: a request born from a withdrawal whose person has agreed again is cancelled.
 */
final class AcceptDeletion
{
    private const array FROM = ['received', 'in_progress'];

    public function __construct(
        private readonly DataRequests $requests,
        private readonly StepUpGate $stepUp,
        private readonly DeletionLocks $locks,
        private readonly DeletionChecks $checks,
        private readonly DeletionDates $dates,
        private readonly DeletionNotices $notices,
        private readonly ConsumeTicket $tickets,
        private readonly DeviceSessionRevoker $devices,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  string  $typed  the last 3 digits of the requester's masked phone; for origin `operations` the last 4 characters of the request id
     */
    public function handle(User $admin, string $requestId, string $typed): DataRightsRequest
    {
        $found = $this->requests->find($requestId);
        Gate::forUser($admin)->authorize('accept', $found);
        if (! $this->stepUp->isFresh()) {
            throw AuthProblem::stepUpRequired();
        }

        // The login of a manager who asked is read for their right to ask, so it is held as well.
        $answer = $this->locks->run($found->person_id, fn (Person $person): DataRightsRequest|DeletionStop => $this->accept($admin, $person, $found->id, $typed),
            $found->getAttribute('origin') === 'operations' ? [] : [$found->requested_by]);

        // Said after the commit: a cancelled request has to stay cancelled.
        return $answer instanceof DeletionStop ? throw new DeletionRefused($answer) : $answer;
    }

    private function accept(User $admin, Person $person, string $requestId, string $typed): DataRightsRequest|DeletionStop
    {
        $request = DataRightsRequest::query()->whereKey($requestId)->lockForUpdate()->firstOrFail();
        Gate::forUser($admin)->authorize('accept', $request);
        if (! self::startsFrom($request)) {
            throw new AccountsProblem(self::notFrom($request), 409, DeletionRefused::FIELD);
        }
        $this->confirm($request, $typed);

        $stop = $this->checks->atAccept($request, $admin);
        if ($stop !== null) {
            if ($stop->cancelsRequest) {
                $this->cancel($request);
            }

            return $stop;
        }

        return $this->switchOff($admin, $person, $request);
    }

    /**
     * Somebody who was erased and is here again from a copy that knows nothing of their acceptance, with something open (EraseAgain, which holds the locks).
     * The admin who opens the app says yes, with a reason in the audit log; the checks of an accept were passed the first time.
     */
    public function again(User $admin, Person $person, DataRightsRequest $request): void
    {
        if ($request->status === 'waiting_patient') {
            $request->forceFill(['status' => 'in_progress'])->save();
        }
        $this->switchOff($admin, $person, $request);
    }

    private function switchOff(User $admin, Person $person, DataRightsRequest $request): DataRightsRequest
    {
        $before = $request->status;
        $now = $this->clock->now();
        $request->forceFill(['status' => 'switched_off', 'accepted_by' => $admin->id, 'switched_off_at' => $now, 'erase_after' => $this->dates->eraseAfter($now)])->save();
        if ($person->user_id !== null) {
            $this->close($person->user_id, $admin, $now);
        }
        $request->refresh();
        $this->audit->audit('deletion.accepted', $request, before: ['status' => $before], after: [
            'status' => 'switched_off', 'person_id' => $person->id, 'erase_after' => $request->erase_after?->toIso8601ZuluString(),
        ]);
        $this->notices->accepted($request);

        return $request;
    }

    /** Is this a deletion an admin may accept from where it stands. The page asks it too. */
    public static function startsFrom(DataRightsRequest $request): bool
    {
        return $request->type === 'deletion' && in_array($request->status, self::FROM, true);
    }

    /** What an undo and an accept answer for a request that does not stand where they start. */
    public static function notFrom(DataRightsRequest $request): string
    {
        return match (true) {
            $request->status === 'switched_off' => 'request_switched_off',
            $request->status === 'cancelled' => 'request_cancelled',
            in_array($request->status, DataRequests::OPEN, true) => 'request_step_not_open',
            default => 'data_request_closed',
        };
    }

    private function confirm(DataRightsRequest $request, string $typed): void
    {
        $phone = User::query()->whereKey($request->requested_by)->first()?->phone_enc;
        $right = $request->getAttribute('origin') === 'operations' ? substr($request->id, -4) : substr((string) $phone, -3);
        if ($right === '') {
            throw new AccountsProblem('requester_not_entitled', 409, DeletionRefused::FIELD);
        }
        if (! hash_equals($right, strtolower(trim($typed)))) {
            throw ValidationException::withMessages(['typed' => [Words::get('accounts_deletion.typed_wrong')]]);
        }
    }

    /** From `active`. An accept never meets another login, DeletionChecks refused it under the lock that is still held; after a restore one may be locked, and stays so. */
    private function close(string $userId, User $admin, CarbonImmutable $now): void
    {
        $at = $now->format('Y-m-d H:i:s.uP');
        if (User::query()->whereKey($userId)->where('status', 'active')->update(['status' => 'closed', 'closed_at' => $at, 'updated_at' => $at]) !== 1
            && User::query()->whereKey($userId)->where('status', 'locked')->update(['closed_at' => $at, 'updated_at' => $at]) !== 1) {
            throw new LogicException('a deletion was accepted for a login that is neither active nor locked');
        }
        $this->tickets->voidAll($userId);
        $this->devices->revokeAll($userId, null, $admin->id);
    }

    private function cancel(DataRightsRequest $request): void
    {
        $before = $request->status;
        $request->forceFill(['status' => 'cancelled'])->save();
        $this->audit->audit('data_request.cancelled', $request, before: ['status' => $before], after: ['status' => 'cancelled', 'reason' => 'consent_given']);
        $this->requests->tellRequester($request, null);
    }
}
