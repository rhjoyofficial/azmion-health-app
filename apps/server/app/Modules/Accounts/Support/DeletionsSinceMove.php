<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\Person;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * The deletions somebody asked for with an account since a wrong number move, when its number comes back (plan-WP-08
 * decisions 37 and 51, CR-28): whoever had the account did not speak for its owner, so every one that has not ended is
 * cancelled, for the own person and for each dependant, and a person switched off by one is on again. One the owner asked
 * for before the move stands: its account comes back `closed`, with the days it had.
 *
 * Called in the transaction of the approval, which holds the family, the persons and the account.
 */
final class DeletionsSinceMove
{
    public function __construct(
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
        $own = (string) Person::query()->where('user_id', $account->id)->value('id');
        $off = SwitchedOff::requestsOf($own === '' ? [] : [$own])[$own] ?? null;

        return $off !== null && $off->created_at->lessThan($since) ? ['status' => 'closed'] : ['status' => 'active', 'closed_at' => null];
    }

    /** After that UPDATE, so the notices find the number that is the owner's again. */
    public function cancel(User $account, CarbonImmutable $since): void
    {
        $asked = DataRightsRequest::query()->where('type', 'deletion')->whereIn('status', DataRequests::LIVE)
            ->where('created_at', '>=', $since->format('Y-m-d H:i:s.uP'))
            ->where(fn (Builder $whose) => $whose->where('requested_by', $account->id)
                ->orWhereIn('person_id', Person::query()->select('id')->where('user_id', $account->id)))
            ->orderBy('id')->lockForUpdate()->get();
        foreach ($asked as $request) {
            $before = $request->status;
            $request->forceFill(['status' => 'cancelled'])->save();
            $this->audit->audit('data_request.cancelled', $request, before: ['status' => $before], after: ['status' => 'cancelled'], reason: GrantsSinceMove::REASON);
            $before === 'switched_off' ? $this->notices->kept($request) : $this->requests->tellRequester($request, null);
        }
        // Who may do what was read while they were switched off.
        $this->access->forget();
    }
}
