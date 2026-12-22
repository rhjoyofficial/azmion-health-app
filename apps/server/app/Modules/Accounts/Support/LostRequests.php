<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Closes the data requests of somebody who may ask no more (plan-WP-08, decisions after review RW8D1, R1 to R6): as
 * `cancelled`, without an outcome, with the reason in the audit row, its export stopped. The family Actions call it in the
 * transaction that ends the right, so nothing wakes up when a manager comes back; a step of staff, a new ask and the
 * export job call it for what they meet.
 *
 * Lock order: the family groups, the persons, the user rows, then the request rows in id order, then the invitations.
 */
final class LostRequests
{
    private const string REASON = 'requester_without_right';

    public function __construct(
        private readonly DataRequests $requests,
        private readonly PersonAccess $access,
        private readonly Families $families,
        private readonly FormerFamily $former,
        private readonly ExportJobs $exports,
        private readonly AuditLogger $audit,
    ) {}

    /** An adult left this group or was taken out: what they had asked for its dependants, also for removed ones. */
    public function closeOf(User $asker, string $groupId): void
    {
        $this->closeLost(DataRightsRequest::query()->where('requested_by', $asker->id)
            ->whereIn('person_id', FamilyMember::query()->select('person_id')->where('family_group_id', $groupId)->where('member_role', 'dependant')));
    }

    /** A dependant was removed: a correction and a deletion end with it, an export keeps the restore window. */
    public function closeAbout(string $personId): void
    {
        $this->closeLost(DataRightsRequest::query()->where('person_id', $personId));
    }

    /**
     * Closes one open request; the caller holds its row and has asked askerRight(). The asker hears it, and so does
     * everybody who may ask for that person now, except $askingNow, who is just doing that. Never why somebody left.
     */
    public function close(DataRightsRequest $request, ?User $askingNow = null): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('a request is closed inside the transaction that asked for its right');
        }
        $before = $request->status;
        $request->forceFill(['status' => 'cancelled'])->save();
        $this->audit->audit('data_request.cancelled', $request, before: ['status' => $before], after: ['status' => 'cancelled'], reason: self::REASON);
        if ($request->export_job_id !== null) {
            $this->exports->drop($request->export_job_id);
        }

        $asker = User::query()->find($request->requested_by);
        if ($asker !== null && $asker->status === 'active' && $asker->account_kind === 'patient') {
            AccountNotices::sendAfterCommit($asker, 'accounts.data_request_closed');
        }
        $person = Person::query()->findOrFail($request->person_id);
        foreach ($this->mayAskNow($person, $request->type) as $user) {
            if ($user->id !== $request->requested_by && $user->id !== $askingNow?->id) {
                AccountNotices::sendAfterCommit($user, 'accounts.data_request_unfinished', ['name' => $person->display_name], personId: $person->id);
            }
        }
    }

    /** @param  Builder<DataRightsRequest>  $asked */
    private function closeLost(Builder $asked): void
    {
        $this->access->forget();
        foreach ($asked->whereIn('status', DataRequests::OPEN)->where('origin', '!=', 'operations')->orderBy('id')->lockForUpdate()->get() as $request) {
            if ($this->requests->askerRight($request) === AskerRight::Lost) {
                $this->close($request);
            }
        }
    }

    /** @return list<User> with an active login: the person or the live managers; for the export of a removed dependant, inside the window, the managers it was removed from */
    private function mayAskNow(Person $person, string $type): array
    {
        if ($person->erased_at !== null) {
            return [];
        }
        if ($person->deleted_at === null) {
            return array_values(array_filter($this->families->managersOf($person), fn (User $user): bool => $user->status === 'active'));
        }

        return $type !== 'export' ? [] : array_values(array_filter($this->former->managersOf($person->id),
            fn (User $user): bool => $this->access->basis($user, $person->id, Scope::RemovedRecord) !== null));
    }
}
