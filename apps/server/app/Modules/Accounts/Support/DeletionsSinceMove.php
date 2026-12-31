<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;

/**
 * The deletions somebody asked for with an account since a wrong number move, when its number comes back (plan-WP-08
 * decisions 37 and 51, CR-28): whoever had the account did not speak for its owner, and neither did the adults it let into
 * a family (FamiliesSinceMove). So every one that has not ended is cancelled, for the own person and for each dependant, and
 * a person switched off by one is on again. One the owner asked for before the move stands: its account comes back `closed`,
 * with the days it had. With one exception (review RW8F1, M1): when a family of theirs would have dependants and nobody who
 * can keep them, its accept is taken back, as an admin's undo does it, and the account is open.
 *
 * Called in the transaction of the approval, which holds the families, the persons and the logins.
 */
final class DeletionsSinceMove
{
    public function __construct(
        private readonly FamiliesSinceMove $families,
        private readonly AcceptTakenBack $accept,
        private readonly DataRequests $requests,
        private readonly DeletionNotices $notices,
        private readonly PersonAccess $access,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * What the login is once the lock of the wrong move is lifted, for the one UPDATE that lifts it.
     *
     * @return array{status: 'active'|'closed', closed_at?: null}
     */
    public function loginAfter(User $account, CarbonImmutable $since): array
    {
        $off = $this->olderThan($account, $since);

        return $off !== null && (self::isOfRestore($off) || ! $this->families->needOwner($account->id, $since))
            ? ['status' => 'closed'] : ['status' => 'active', 'closed_at' => null];
    }

    /**
     * After that UPDATE and before the families change: the database lets nobody be taken out of a family while its last
     * other adult is switched off.
     *
     * @return array{acceptUndone: bool, tell: Closure(): void} tell: the notices, for when the families are settled, so they
     *                                                          go to the owner's number and to nobody who left
     */
    public function cancel(User $account, CarbonImmutable $since): array
    {
        $older = $account->status === 'active' ? $this->olderThan($account, $since) : null;
        if ($older !== null) {
            $older = DataRightsRequest::query()->whereKey($older->id)->lockForUpdate()->firstOrFail();
            $this->accept->handle($older, GrantsSinceMove::REASON);
        }

        $going = $this->families->goingWith($account->id, $since);
        $asked = DataRightsRequest::query()->where('type', 'deletion')->whereIn('status', DataRequests::LIVE)->where('origin', '!=', DataRequests::RESTORE)
            ->where('created_at', '>=', $since->format('Y-m-d H:i:s.uP'))
            ->where(function (Builder $whose) use ($account, $going): void {
                $whose->where('requested_by', $account->id)->orWhereIn('person_id', Person::query()->select('id')->where('user_id', $account->id));
                foreach ($going as $groupId => $users) {
                    $whose->orWhere(fn (Builder $theirs) => $theirs->whereIn('requested_by', $users)
                        ->whereIn('person_id', FamilyMember::query()->select('person_id')->where('family_group_id', $groupId)->where('member_role', 'dependant')));
                }
            })
            ->orderBy('id')->lockForUpdate()->get();
        $wasOff = [];
        foreach ($asked as $request) {
            $before = $request->status;
            $wasOff[$request->id] = $before === 'switched_off';
            $request->forceFill(['status' => 'cancelled'])->save();
            $this->audit->audit('data_request.cancelled', $request, before: ['status' => $before], after: ['status' => 'cancelled'], reason: GrantsSinceMove::REASON);
        }
        // Who may do what was read while they were switched off.
        $this->access->forget();

        return ['acceptUndone' => $older !== null, 'tell' => function () use ($older, $asked, $wasOff, $going): void {
            if ($older !== null) {
                $this->notices->acceptUndone($older->refresh());
            }
            $gone = array_merge(...array_values($going));
            foreach ($asked as $request) {
                if ($wasOff[$request->id]) {
                    $this->notices->kept($request);
                }
                if (in_array($request->requested_by, $gone, true)) {
                    // As for anybody who leaves a family: their request was closed, without the name of whom it was about.
                    AccountNotices::sendAfterCommit(User::query()->findOrFail($request->requested_by), LostRequests::CLOSED);
                } elseif (! $wasOff[$request->id]) {
                    $this->requests->tellRequester($request, null);
                }
            }
        }];
    }

    /** The accepted deletion of the account's own person that its owner asked for before the move, or null. */
    private function olderThan(User $account, CarbonImmutable $since): ?DataRightsRequest
    {
        $own = (string) Person::query()->where('user_id', $account->id)->value('id');
        $off = SwitchedOff::requestsOf($own === '' ? [] : [$own])[$own] ?? null;

        return $off !== null && (self::isOfRestore($off) || $off->created_at->lessThan($since)) ? $off : null;
    }

    /** They were erased already and only a copy brought them back, so nobody takes that deletion back, whenever the number moved. */
    private static function isOfRestore(DataRightsRequest $request): bool
    {
        return $request->getAttribute('origin') === DataRequests::RESTORE;
    }
}
