<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Moves;

use App\Core\Notify\Sms\SmsUnavailable;
use App\Models\User;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\MoveDecision;
use App\Modules\Accounts\Support\PhoneMoveNotices;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Staff send the warning to the old number, when the queue could not (plan-WP-08 decision 37, review RW8D2 M-2): a move whose
 * owner was not warned can never be approved. Only while none was sent: a second warning has nothing to add, and the button
 * must not be a way to flood a number.
 */
final class WarnMoveOwner
{
    public function __construct(
        private readonly MoveDecision $decision,
        private readonly PhoneMoveNotices $notices,
    ) {}

    /** @throws AccountsProblem|AuthorizationException */
    public function handle(User $staff, string $requestId): void
    {
        [$request, $phone] = DB::transaction(function () use ($staff, $requestId): array {
            $request = $this->decision->take($staff, $requestId, ['pending', 'verified']);
            if ($request->owner_warned_at !== null) {
                throw new AccountsProblem('phone_move_changed', 409);
            }

            return [$request, (string) $this->decision->owner($request)->phone_enc];
        }, 2);

        try {
            $this->notices->warnOwner($request, $phone);
        } catch (SmsUnavailable) {
            throw new AccountsProblem('phone_move_text_not_sent', 503);
        }
    }
}
