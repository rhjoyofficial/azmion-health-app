<?php

declare(strict_types=1);

namespace App\Modules\Support\Support;

use App\Models\User;
use App\Modules\Support\Models\Complaint;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Nobody lists, reads or handles their own case on the side of the staff (plan-WP-15 decision 30): not the one it is about, not the
 * doctor of its consult or booking from the first second, not whoever filed it; each also not with another login on the same number.
 *
 * The rule stands in the database, `complaint_party()` (015025), which asks it again for the handler and for every line. Here is the
 * one place of the app that asks: for one case, for a list, and for whoever would get a notice.
 */
final class ComplaintParties
{
    public static function isParty(Complaint $complaint, User $user): bool
    {
        return self::isPartyId($complaint, $user->id);
    }

    public static function isPartyId(Complaint $complaint, string $userId): bool
    {
        return (bool) DB::scalar('SELECT complaint_party(c, ?::uuid) FROM complaints c WHERE c.id = ?', [$userId, $complaint->id]);
    }

    /** One human with two logins has the same number on both. */
    public static function isSamePerson(User $one, string $otherLogin): bool
    {
        return $one->id === $otherLogin
            || DB::table('users as me')->join('users as other', 'other.phone_hash', '=', 'me.phone_hash')->where('me.id', $one->id)->where('other.id', $otherLogin)->exists();
    }

    /**
     * @param  Builder<Complaint>  $complaints
     * @return Builder<Complaint>
     */
    public static function without(Builder $complaints, User $user): Builder
    {
        return $complaints->whereRaw('NOT complaint_party(complaints, ?::uuid)', [$user->id]);
    }
}
