<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Settings\SettingsService;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * How long a lost-number request waits before it can be approved (CR-33): `accounts.phone_move_wait_hours` from the moment
 * it was opened, so the owner has time to read the warning on the old number and stop it. Read on every call: a changed
 * setting counts for the requests that wait already, and a request that goes back to be checked keeps its time.
 */
final class MoveWait
{
    public function __construct(private readonly SettingsService $settings) {}

    /** The earliest time of an approval. */
    public function until(PhoneChangeRequest $request): CarbonImmutable
    {
        $opened = $request->created_at ?? throw new LogicException("The number move {$request->id} has no created_at.");

        return $opened->addHours($this->settings->int('accounts.phone_move_wait_hours'));
    }
}
