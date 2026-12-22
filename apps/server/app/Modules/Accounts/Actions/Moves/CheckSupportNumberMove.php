<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Moves;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\MoveDecision;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * The first of the two people (plan-WP-08 decision 37): after the video call with the person, which happens outside this
 * system, an OPS or ADM user marks the request `verified`, with a note of that call (`check_note`) and a written reason
 * (the audit row). Nothing moves yet: a second person approves.
 */
final class CheckSupportNumberMove
{
    public function __construct(
        private readonly MoveDecision $decision,
        private readonly AuditLogger $audit,
    ) {}

    /** @throws AccountsProblem|AuthorizationException */
    public function handle(User $checker, string $requestId, string $note, string $reason): void
    {
        DB::transaction(function () use ($checker, $requestId, $note, $reason): void {
            $request = $this->decision->take($checker, $requestId, ['pending']);
            $this->decision->refuseOwnNumber($checker, $request);
            $request->forceFill(['status' => 'verified', 'checked_by' => $checker->id, 'check_note' => $note])->save();
            $this->audit->audit('phone_move.checked', $request, ['status' => 'pending'], ['status' => 'verified', 'checked_by' => $checker->id], $reason);
        }, 2);
    }
}
