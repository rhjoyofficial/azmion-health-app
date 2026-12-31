<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Foundation\Models\StaffAccount;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\DeviceSessionRevoker;

/**
 * Somebody works for this partner no more (plan-WP-22 decision 13): the role of that partner ends, every device is signed out at once and
 * no ticket that is still open acts on the login. The login itself stays, for the history of the orders, and opens nothing. Inside the
 * transaction of the caller, who holds the partner and ends its own row there.
 */
final class ClosePartnerLogin
{
    public function __construct(
        private readonly RevokeRole $revoke,
        private readonly ConsumeTicket $tickets,
        private readonly DeviceSessionRevoker $devices,
        private readonly AuditLogger $audit,
    ) {}

    /** @throws AuthProblem */
    public function handle(User $actor, User $login, string $partnerId, string $reason): void
    {
        // Takes the row lock of the login first.
        $this->revoke->handle($login, 'PU', 'partner', $partnerId);
        $this->tickets->voidAll($login->id);
        $signedOut = $this->devices->revokeAll($login->id, revokedBy: $actor->id);
        $this->audit->audit('partner_login.closed', StaffAccount::subject($login->id), [], ['devices_signed_out_count' => count($signedOut)], $reason);
    }
}
