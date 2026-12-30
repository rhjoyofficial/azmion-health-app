<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Models\User;
use App\Modules\Accounts\Support\PersonsNear;
use App\Modules\Calls\Support\ConsultState;
use App\Modules\Payments\Support\ConsultMoneyReader;
use App\Modules\Payments\Support\TwoPeople;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Does somebody of the office stand on a side of this consult (plan-WP-17 decisions 20 and 24)? Asked before the record is read, which
 * may hold what the family must not learn, before a prescription is cancelled, and before a consult is closed for a doctor, which gives money
 * back and is nobody's own word.
 * The sides are the doctor of the consult, the patient, whoever paid, and whoever manages or cares for one of them: the rule of the money
 * (plan-WP-13 decision 44), by every login with the same phone number. That rule does not know a husband and a wife without a child, so
 * everybody the family module knows near the reader counts too (PersonsNear, as in plan-WP-15 decision 21). It names too many rather than
 * too few, also somebody who has left the family; that is right here, because a colleague does it instead.
 */
final readonly class OwnSide
{
    public function __construct(private TwoPeople $people, private ConsultMoneyReader $money, private PersonsNear $near) {}

    public function isOwn(User $by, ConsultState $consult): bool
    {
        $doctorUserId = (string) DB::table('doctors')->where('id', $consult->doctorId)->value('user_id');

        $payers = $this->money->payersOf($consult->bookingId);

        return $this->people->isOwn($by, $doctorUserId, $consult->personId)
            || array_any($payers, fn (string $payerId): bool => $this->people->isOwn($by, $payerId))
            || $this->isNear($by, $consult->personId, [$doctorUserId, ...$payers]);
    }

    /** @param  list<string>  $logins */
    private function isNear(User $by, string $personId, array $logins): bool
    {
        $near = $this->near->of($by);

        return in_array($personId, $near, true) || DB::table('persons')->join('users', 'users.id', '=', 'persons.user_id')->whereIn('persons.id', $near)
            ->where(static fn (Builder $theirs): Builder => $theirs->whereIn('users.id', $logins)
                ->orWhereIn('users.phone_hash', DB::table('users')->whereIn('id', $logins)->whereNotNull('phone_hash')->select('phone_hash')))->exists();
    }
}
