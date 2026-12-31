<?php

declare(strict_types=1);

namespace App\Modules\Services\DataRights;

use App\Modules\Services\Actions\Office\SetPartnerStatus;
use App\Modules\Services\Models\ServiceOrder;

/** Does a partner still work for this person, or wait for their payment? */
final class LiveOrders
{
    public const string WORD = 'live_order';

    public function hasAny(string $personId): bool
    {
        return ServiceOrder::query()->where('person_id', $personId)->whereIn('status', SetPartnerStatus::OPEN)->exists();
    }
}
