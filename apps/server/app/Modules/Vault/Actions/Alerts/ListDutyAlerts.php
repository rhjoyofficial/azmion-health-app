<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Alerts;

use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Models\User;
use App\Modules\Vault\Models\CriticalAlert;
use App\Modules\Vault\Support\AlertDesk;

/** The alerts before a doctor on duty (plan-WP-18 decision 32). A row says nothing of the person, so the list writes no access log. */
final readonly class ListDutyAlerts
{
    public function __construct(private AlertDesk $desk) {}

    /** @return Paginated<CriticalAlert> the open ones longest waiting first, the finished ones newest first */
    public function handle(User $user, ListQuery $list, bool $isClosed): Paginated
    {
        $seat = $this->desk->seatOrFail($user);

        return $isClosed
            ? $list->defaultSort('-raised_at')->cursor($this->desk->closedFor($seat)->with('observation'))
            : $list->defaultSort('raised_at')->cursor($this->desk->openFor($seat)->with('observation'));
    }
}
