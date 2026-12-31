<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Desk\DeskCount;
use App\Core\Desk\DeskLine;
use App\Core\Desk\DeskWork;
use App\Models\User;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\PhoneChangeRequest;

/** Lost numbers that wait for a check, and what patients asked about their own data. */
final readonly class AccountsDesk implements DeskWork
{
    public function __construct(private DeskCount $count) {}

    public function linesFor(User $staff): array
    {
        return [
            ...($staff->can('accounts.phone_move.approve') ? ['phone_moves' => fn (): ?DeskLine => $this->count->since(
                PhoneChangeRequest::query()->where('method', 'support_check')->whereIn('status', ['pending', 'verified']), 'created_at', '/admin/phone-moves')] : []),
            ...($staff->can('accounts.data_rights.process') ? ['data_requests' => fn (): ?DeskLine => $this->count->due(
                DataRightsRequest::query()->whereIn('status', DataRequests::OPEN), 'due_at', '/admin/data-requests')] : []),
        ];
    }
}
