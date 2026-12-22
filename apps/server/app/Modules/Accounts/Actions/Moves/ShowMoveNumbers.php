<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Moves;

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AccessLogger;
use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\MoveDecision;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Both full numbers of an open support number move, for the two calls of a check (plan-WP-08 decision 37, review RW8D2 H-3).
 * Without them staff could only speak with somebody who calls in, which is what a thief does. Every press writes an audit
 * row and an access row in the same transaction, and neither holds a number.
 */
final class ShowMoveNumbers
{
    public function __construct(
        private readonly MoveDecision $decision,
        private readonly AuditLogger $audit,
        private readonly AccessLogger $access,
    ) {}

    /**
     * @return array{old: string, new: string}
     *
     * @throws AccountsProblem|AuthorizationException
     */
    public function handle(User $staff, string $requestId): array
    {
        return DB::transaction(function () use ($staff, $requestId): array {
            $request = $this->decision->take($staff, $requestId, ['pending', 'verified']);
            $this->decision->refuseOwnNumber($staff, $request);
            // Never the number of an account that moved on by itself: it is not the number of this request.
            $owner = $this->decision->owner($request);
            $this->audit->audit('phone_move.numbers_shown', $request);
            $personId = Person::query()->where('user_id', $owner->id)->value('id');
            if (is_string($personId)) {
                $this->access->log($personId, $request, AccessBasis::StaffPermission);
            }

            return ['old' => (string) $owner->phone_enc, 'new' => (string) $request->new_phone_enc];
        }, 2);
    }
}
