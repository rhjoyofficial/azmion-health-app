<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions;

use App\Core\Time\Clock;
use App\Modules\Calls\Models\Consult;
use InvalidArgumentException;
use LogicException;

/**
 * The consult follows its booking until the call starts (plan-WP-12 decision 26): paid makes it `waiting`, a booking that ends
 * makes it `cancelled`. It never changes the time: a consult has none of its own. A booking whose hold ran out leaves its
 * consult at `pending_payment`, or a late payment could not bring it back (decision 21). From the call on WP-16 moves the state.
 */
final class MoveConsult
{
    private const array FROM = ['waiting' => ['pending_payment'], 'cancelled' => ['pending_payment', 'waiting']];

    public function __construct(private readonly Clock $clock) {}

    public function handle(string $bookingId, string $status): void
    {
        $from = self::FROM[$status] ?? throw new InvalidArgumentException("booking does not set a consult to {$status}");
        // The old state stands in the WHERE: a second writer waits here and then finds nothing to change.
        $moved = Consult::query()->where('booking_id', $bookingId)->whereIn('status', $from)
            ->update(['status' => $status, 'updated_at' => $this->clock->now()]);
        if ($moved !== 1) {
            throw new LogicException("the consult of booking {$bookingId} cannot become {$status}");
        }
    }
}
