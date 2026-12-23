<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Moves;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\MoveDecision;
use App\Modules\Accounts\Support\PhoneMoveNotices;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Staff refuse a support number move, waiting or checked (plan-WP-08 decision 37). One person is enough: nothing moves. The
 * new number hears that it was refused and why in general words; the written reason, which may name the account or say what
 * did not match, is on the audit row only, because the person who asked may not be the owner.
 */
final class RefuseSupportNumberMove
{
    public function __construct(
        private readonly MoveDecision $decision,
        private readonly Clock $clock,
        private readonly AuditLogger $audit,
        private readonly PhoneMoveNotices $notices,
    ) {}

    /** @throws AccountsProblem|AuthorizationException */
    public function handle(User $staff, string $requestId, string $reason): void
    {
        DB::transaction(function () use ($staff, $requestId, $reason): void {
            $request = $this->decision->take($staff, $requestId, ['pending', 'verified'], pastItsTime: true);
            $this->decision->refuseOwnNumber($staff, $request);
            $before = $request->status;
            $new = $request->new_phone_enc;
            $request->forceFill(['status' => 'rejected', 'refused_at' => $this->clock->now(), 'new_phone_enc' => null])->save();
            $this->audit->audit('phone_move.refused', $request, ['status' => $before], ['status' => 'rejected'], $reason);
            if ($new !== null) {
                $this->notices->refusedAfterCommit($new);
            }
        }, 2);
    }
}
