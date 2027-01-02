<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support\Erasure;

use App\Models\User;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\DataRequests;
use App\Modules\Accounts\Support\DeletionChecks;
use App\Modules\Accounts\Support\FormerFamily;
use Illuminate\Support\Facades\DB;

/**
 * Whether the last notice of a deletion still counts (plan-WP-08 decision 51, "A notice that no longer counts"), so that
 * nobody is erased on a text that went to a lost number, to a locked parent, or past a parent who can act again. It only
 * reads; whoever asks holds the locks of DeletionLocks. What is not clearly right does not count: then the person gets a new
 * text and full days.
 */
final class LastNotice
{
    /** After one of these the number of the notice may be in other hands, or its owner could not act on it. */
    private const array VOIDED_BY = ['phone_changed', 'account_locked'];

    public function __construct(private readonly DeletionChecks $checks, private readonly FormerFamily $former) {}

    public function counts(DataRightsRequest $request, Person $person): bool
    {
        if ($request->last_notice_at === null || $request->last_notice_to === null) {
            return false;
        }
        if ($person->user_id !== null) {
            return $this->reached($request, [$person->user_id]);
        }
        if ($person->deleted_at !== null) {
            // Nobody of that family is left: operations got the notice, and an empty list is right as long as that stays so.
            return $this->reached($request, self::ids($this->former->managersOf($person->id)));
        }
        $keepers = self::ids($this->checks->keepers($person->id));

        // After a restore nobody can press Keep, so nobody has to be left who could.
        return ($keepers !== [] || $request->getAttribute('origin') === DataRequests::RESTORE) && $this->reached($request, $keepers);
    }

    /**
     * Every one of them was handed the notice, and none had their number changed or their login locked since.
     *
     * @param  list<string>  $userIds
     */
    private function reached(DataRightsRequest $request, array $userIds): bool
    {
        return array_diff($userIds, (array) $request->last_notice_to) === []
            && ! DB::table('auth_events')->whereIn('user_id', $userIds)->whereIn('event', self::VOIDED_BY)
                ->where('occurred_at', '>=', $request->last_notice_at?->format('Y-m-d H:i:s.uP'))->exists();
    }

    /**
     * @param  list<User>  $users
     * @return list<string>
     */
    private static function ids(array $users): array
    {
        return array_map(fn (User $user): string => $user->id, $users);
    }
}
