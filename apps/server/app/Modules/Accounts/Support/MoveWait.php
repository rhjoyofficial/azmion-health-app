<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Settings\SettingsService;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use Carbon\CarbonImmutable;

/**
 * How long a lost-number request waits before it can be approved (CR-33): `accounts.phone_move_wait_hours` from the moment
 * the old number was sent the warning (review RW8D2, M-2), so the owner has time to read it and stop the move. Read on every call: a changed
 * setting counts for the requests that wait already, and a request that goes back to be checked keeps its time.
 */
final class MoveWait
{
    public function __construct(private readonly SettingsService $settings) {}

    /** The earliest time of an approval; null when the owner was never warned, and then there is none. */
    public function until(PhoneChangeRequest $request): ?CarbonImmutable
    {
        return $request->owner_warned_at?->addHours($this->settings->int('accounts.phone_move_wait_hours'));
    }
}
