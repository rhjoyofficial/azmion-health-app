<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\People\Contracts\WayBack;
use App\Core\People\WayBackFacts;
use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Accounts\Models\Person;
use Carbon\CarbonImmutable;

/**
 * The way back of a switched-off account (plan-WP-08 decisions 24 and 51), for the sign-in gate on the website and in the
 * app. The tick is asked for unless the latest answer on the required text is "given"; a newer text is the next gate's.
 */
final class AccountWayBack implements WayBack
{
    public function __construct(private readonly ConsentStatus $consent) {}

    public function of(string $userId): ?WayBackFacts
    {
        $personId = Person::query()->where('user_id', $userId)->value('id');
        $request = is_string($personId) ? (SwitchedOff::requestsOf([$personId])[$personId] ?? null) : null;
        // Somebody who was erased already and is here from a copy again has none (EraseAgain).
        if ($request === null || $request->erase_after === null || $request->getAttribute('origin') === DataRequests::RESTORE) {
            return null;
        }

        return new WayBackFacts(CarbonImmutable::parse($request->erase_after), $this->consent->stateOf($request->person_id, 'signup_required') !== 'given');
    }
}
