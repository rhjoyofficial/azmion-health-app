<?php

declare(strict_types=1);

namespace App\Modules\Services\DataRights;

use App\Modules\Services\Actions\Office\SetPartnerStatus;
use App\Modules\Services\Models\ServiceOrder;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/** Does a partner still work for this person, or wait for their payment? */
final class LiveOrders
{
    public const string WORD = 'live_order';

    public function hasAny(string $personId): bool
    {
        return self::open($personId)->exists();
    }

    /** When the oldest of them was made. */
    public function firstMade(string $personId): ?CarbonImmutable
    {
        return self::open($personId)->orderBy('created_at')->orderBy('id')->first(['id', 'created_at'])?->created_at;
    }

    /** @return Builder<ServiceOrder> */
    private static function open(string $personId): Builder
    {
        return ServiceOrder::query()->where('person_id', $personId)->whereIn('status', SetPartnerStatus::OPEN);
    }
}
