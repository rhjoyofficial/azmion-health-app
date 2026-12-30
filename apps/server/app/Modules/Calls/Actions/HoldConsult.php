<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions;

use Illuminate\Support\Facades\DB;

/**
 * Takes the consult of a booking for the rest of the transaction and says where it stands. The row is written without a change: a row that
 * is only locked does not stop a call that begins at this moment, it would go on with what it read before. After the booking in the lock order.
 */
final class HoldConsult
{
    /** @return string|null `consults.status`; null: there is no consult */
    public function handle(string $bookingId): ?string
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('a consult is held inside a transaction');
        }
        $rows = DB::select('UPDATE consults SET updated_at = updated_at WHERE booking_id = ? RETURNING status', [$bookingId]);

        return $rows === [] ? null : (string) $rows[0]->status;
    }
}
