<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Foundation\Support\TicketKind;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * How long a lost-number request waits before it can be approved (CR-33): the hours of `accounts.phone_move_wait_hours` from
 * the moment the old number was sent the warning (review RW8D2, M-2), so the owner has time to read it and stop the move. The
 * hours are written on the request when it opens: a changed setting counts for the requests after it (L-6), and one that
 * goes back to be checked keeps its time.
 */
final class MoveWait
{
    public const string SETTING = 'accounts.phone_move_wait_hours';

    /** A shorter wait than this is told to every admin (MoveWaitShortened). */
    public const int A_DAY = 24;

    /** Days until a request nobody decided closes itself (review RW8D2, M-3): as long as the owner's link to stop it lives. */
    public const int OPEN_DAYS = TicketKind::OBJECTION_DAYS;

    /** The end of an open request: from then on nothing but a refusal is left to it. */
    public static function closesAt(PhoneChangeRequest $request): CarbonImmutable
    {
        $made = $request->created_at ?? throw new LogicException("The number move {$request->id} has no created_at.");

        return $made->addDays(self::OPEN_DAYS);
    }

    /** The earliest time of an approval; null when the owner was never warned, and then there is none. */
    public static function until(PhoneChangeRequest $request): ?CarbonImmutable
    {
        return $request->owner_warned_at?->addHours($request->wait_hours ?? throw new LogicException("The number move {$request->id} has no wait_hours."));
    }
}
