<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The login of a person whose accepted deletion has just ended without an erasure (an undo, or "Keep"): `closed_at` goes,
 * and a `closed` login is `active` again. A `locked` one stays locked: whoever locked it opens it. Under DeletionLocks, in
 * the transaction that moved the request, because a check at the commit refuses a request and a login that disagree.
 */
final class SwitchOn
{
    public function __construct(private readonly Clock $clock) {}

    public function openLogin(Person $person): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('a login is switched on inside the transaction that ends its deletion');
        }
        if ($person->user_id === null) {
            return;
        }
        $now = $this->clock->now()->format('Y-m-d H:i:s.uP');
        $user = User::query()->whereKey($person->user_id)->whereNotNull('closed_at');
        $done = (clone $user)->where('status', 'closed')->update(['status' => 'active', 'closed_at' => null, 'updated_at' => $now])
            + $user->where('status', 'locked')->update(['closed_at' => null, 'updated_at' => $now]);
        if ($done !== 1) {
            throw new LogicException('a switched-off person had a login that was not switched off');
        }
    }
}
