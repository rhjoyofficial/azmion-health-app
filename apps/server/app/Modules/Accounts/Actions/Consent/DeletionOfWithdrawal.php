<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Consent;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Accounts\Actions\DataRights\MakeDataRequest;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Support\DataRequests;
use Illuminate\Support\Facades\DB;

/**
 * The deletion request of a withdrawn required consent (plan-WP-08 decisions 24 and 29). A withdrawal opens one, or leaves
 * the open one of that person as it is. Giving the consent back takes back only the request a withdrawal opened, while it is
 * open: what somebody asked for in so many words stays, and an accepted deletion is ended by Keep alone (CR-28).
 */
final class DeletionOfWithdrawal implements DeletionOnWithdrawal
{
    public const string ORIGIN = 'consent_withdrawal';

    public function __construct(
        private readonly MakeDataRequest $make,
        private readonly DataRequests $requests,
        private readonly AuditLogger $audit,
    ) {}

    public function open(User $actor, string $personId): void
    {
        $this->make->handle($actor, $personId, 'deletion', origin: self::ORIGIN);
    }

    public function cancel(User $actor, string $personId): void
    {
        DB::transaction(function () use ($actor, $personId): void {
            $this->requests->lockPerson($personId);
            $request = DataRightsRequest::query()->where('person_id', $personId)->where('type', 'deletion')->where('origin', self::ORIGIN)
                ->whereIn('status', DataRequests::OPEN)->lockForUpdate()->first();
            if ($request === null) {
                return;
            }
            $before = $request->status;
            $request->forceFill(['status' => 'cancelled'])->save();
            $this->audit->audit('data_request.cancelled', $request, before: ['status' => $before], after: ['status' => 'cancelled'], reason: 'consent_given_again');
            $this->requests->tellRequester($request, $actor);
        }, 2);
    }
}
