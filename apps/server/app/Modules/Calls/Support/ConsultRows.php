<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Modules\Booking\Support\CallBooking;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Consult;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The locks of a running call, in the one order (plan-WP-16, "Lock order"): person, slot, booking, consult, the open session, its
 * participants by id. A job that starts at a session reads the consult's id first without a lock, locks from the front here, and reads
 * again.
 *
 * Each row is written without a change, not only locked: at REPEATABLE READ the later of two would otherwise go on with what it read
 * before.
 */
final class ConsultRows
{
    public function __construct(private readonly CallBooking $booking) {}

    /** The consult and everything before it: for whoever may move the booking too. */
    public function lockWithBooking(string $consultId): Consult
    {
        $this->booking->lock(Consult::query()->findOrFail($consultId, ['id', 'booking_id'])->booking_id);

        return $this->lock($consultId);
    }

    /**
     * For whoever writes who is there: seen, asked for a place, could not come in. While the call has not begun that decides about a
     * no-show, and the no-show is judged under the lock of the booking; so the booking comes first here too (race C13).
     */
    public function lockForPresence(string $consultId): Consult
    {
        return Consult::query()->findOrFail($consultId, ['id', 'started_at'])->started_at === null ? $this->lockWithBooking($consultId) : $this->lock($consultId);
    }

    /** The consult alone: for whoever writes only what lies behind it. */
    public function lock(string $consultId): Consult
    {
        self::insideTransaction();
        DB::update('UPDATE consults SET updated_at = updated_at WHERE id = ?', [$consultId]);

        return Consult::query()->findOrFail($consultId);
    }

    /** The try that is open now, locked; the consult is locked already. */
    public function openSession(string $consultId): ?CallSession
    {
        self::insideTransaction();

        return CallSession::query()->where('consult_id', $consultId)->whereNull('ended_at')->lockForUpdate()->first();
    }

    /** The newest try, open or not, locked. */
    public function newestSession(string $consultId): ?CallSession
    {
        self::insideTransaction();

        return CallSession::query()->where('consult_id', $consultId)->orderByDesc('attempt_no')->lockForUpdate()->first();
    }

    /** @return Collection<int, CallParticipant> */
    public function participants(string $sessionId): Collection
    {
        self::insideTransaction();

        return CallParticipant::query()->where('call_session_id', $sessionId)->orderBy('id')->lockForUpdate()->get();
    }

    private static function insideTransaction(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('the rows of a call are locked inside a transaction');
        }
    }
}
