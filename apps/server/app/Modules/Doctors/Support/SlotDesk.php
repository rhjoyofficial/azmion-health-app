<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Time\Clock;
use App\Modules\Doctors\Contracts\SlotOffer;
use App\Modules\Doctors\Enums\SlotStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The only writer of a slot on the patient's side (plan-WP-12 decision 14): hold, take, free. Each is one UPDATE of the slot
 * row, inside the transaction of the Action that calls it. The slot always comes before the booking (lock order of plan-WP-12),
 * and two slots are taken in the order of their ids.
 *
 * hold() asks everything in its WHERE. Two patients who want one time meet on the row: the second waits, PostgreSQL looks at
 * the new version of the row, `status = 'open'` is no longer true, and no row comes back. "Look first, write then" would let
 * both through. The same UPDATE against ReconcileSlots ends in "held and marked" or "not sold" (see there).
 *
 * free() always says "open". The database turns that into what the slot must be by now (`release_to`, slots_release_guard), so
 * nobody may take it for granted that the time is on sale again.
 */
final class SlotDesk
{
    /** What hold() reads, for SettingsService::readAhead(). */
    public const array SETTINGS = ['booking.max_days_ahead'];

    public function __construct(private readonly Clock $clock, private readonly ListedDoctors $listed, private readonly FreeSlots $free) {}

    /**
     * Holds a free time until $until, or null when it cannot be sold any more: taken, withdrawn, too near, too far, not of this
     * type, or its doctor is not on the list now. $startsAfter: for a sale the end of the hold, for a move or a late payment now.
     *
     * @param  'video'|'audio'  $mode
     */
    public function hold(string $slotId, string $mode, CarbonImmutable $until, CarbonImmutable $startsAfter): ?SlotOffer
    {
        self::insideTransaction();
        [$listed, $values] = $this->listed->rule();
        $rows = DB::select("UPDATE slots s SET status = 'held', hold_expires_at = ?::timestamptz, booking_id = NULL
              FROM doctors d
             WHERE s.id = ?::uuid AND s.status = 'open' AND s.starts_at > ?::timestamptz AND s.starts_at < ?::timestamptz
               AND s.modes @> ARRAY[?]::text[] AND d.id = s.doctor_id AND {$listed}
            RETURNING ".FreeSlots::COLUMNS,
            [FreeSlots::text($until), $slotId, FreeSlots::text($startsAfter), FreeSlots::text($this->free->lastDayEnds($this->clock->now())), $mode, ...$values]);

        return $rows === [] ? null : FreeSlots::offer($rows[0]);
    }

    /**
     * Writes the slot row without changing it and gives its state: whoever changes this slot waits until this transaction ends,
     * and at REPEATABLE READ the later one starts again. The first lock of everything that ends or confirms a booking.
     */
    public function lock(string $slotId): SlotStatus
    {
        self::insideTransaction();
        $rows = DB::select('UPDATE slots SET updated_at = updated_at WHERE id = ?::uuid RETURNING status', [$slotId]);

        return SlotStatus::from($rows[0]->status ?? throw new LogicException("slot {$slotId} does not exist"));
    }

    /** The held time is sold: it names its booking, and the end of the hold goes. */
    public function take(string $slotId, string $bookingId): void
    {
        self::insideTransaction();
        $taken = DB::update("UPDATE slots SET status = 'booked', booking_id = ?::uuid, hold_expires_at = NULL WHERE id = ?::uuid AND status = 'held'", [$bookingId, $slotId]);
        if ($taken !== 1) {
            throw new LogicException("slot {$slotId} is not held");
        }
    }

    /** Lets a held or booked time go. The booking must have left the live states before, or the database refuses. */
    public function free(string $slotId): bool
    {
        self::insideTransaction();

        return DB::update("UPDATE slots SET status = 'open', booking_id = NULL, hold_expires_at = NULL WHERE id = ?::uuid AND status IN ('held','booked')", [$slotId]) === 1;
    }

    /**
     * Lets go of a time that was held until exactly then, and of no other: when the hold was forgotten and freeForgotten() let it go, the
     * time may be held for somebody else by now.
     */
    public function freeHeldUntil(string $slotId, CarbonImmutable $until): bool
    {
        self::insideTransaction();

        return DB::update("UPDATE slots SET status = 'open', booking_id = NULL, hold_expires_at = NULL WHERE id = ?::uuid AND status = 'held' AND hold_expires_at = ?::timestamptz", [$slotId, FreeSlots::text($until)]) === 1;
    }

    /**
     * The safety net of plan-WP-12 decision 23: held times whose hold is over and that no live booking names. There should be
     * none; the job that asks writes a warning for each. A slot somebody writes right now is left for the next run.
     *
     * @param  list<string>  $liveStatuses  the booking states that keep a time
     * @return list<string> the ids of the slots that were let go
     */
    public function freeForgotten(array $liveStatuses, int $limit = 200): array
    {
        self::insideTransaction();
        $rows = DB::select("UPDATE slots SET status = 'open', booking_id = NULL, hold_expires_at = NULL
             WHERE status = 'held' AND id IN (
                SELECT s.id FROM slots s WHERE s.status = 'held' AND s.hold_expires_at < ?::timestamptz
                   AND NOT EXISTS (SELECT 1 FROM bookings b WHERE b.slot_id = s.id AND b.status = ANY (?::text[]))
                 ORDER BY s.id LIMIT {$limit} FOR UPDATE SKIP LOCKED)
            RETURNING id", [FreeSlots::text($this->clock->now()->subMinutes(5)), '{'.implode(',', $liveStatuses).'}']);

        return array_column($rows, 'id');
    }

    private static function insideTransaction(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('a slot is written inside the transaction of its booking');
        }
    }
}
