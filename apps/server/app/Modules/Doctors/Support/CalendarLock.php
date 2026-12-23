<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Http\StaleWrite;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The one meeting point of everything that changes a doctor's calendar: the row of `doctor_calendars` (plan-WP-11
 * decision 31). Taken by a plan, leave or exception save, the reconcile, a bookability change, a duty-role change and every
 * write to a shift's times or members, draft or published. NOT taken by a hold, a booking or a duty status flip.
 *
 * It is a real write (`lock_seq` goes up), never a lock-only read: at READ COMMITTED the second writer waits and then sees
 * what the first one wrote, above that it fails with a serialization error and writes nothing.
 *
 * Lock order of the whole module, never reversed: `users` row, `doctors` row, `doctor_calendars` rows in doctor id order,
 * `slots` rows, `duty_shifts` row, `duty_shift_swap_requests` rows, `duty_shift_members` rows.
 */
final class CalendarLock
{
    /** The weekly plan's version as a page may send it back: 12, "12" or W/"12". */
    private const string SENT = '/\A(?|(?:W\/)?"(\d{1,18})"|(\d{1,18}))\z/';

    /** Locks the calendar of one doctor until the transaction ends; gives the version of the weekly plan. */
    public static function take(string $doctorId): int
    {
        self::insideTransaction('take');

        return (int) DB::scalar(<<<'SQL'
            INSERT INTO doctor_calendars (doctor_id) VALUES (?::uuid)
            ON CONFLICT (doctor_id) DO UPDATE SET lock_seq = doctor_calendars.lock_seq + 1
            RETURNING version
            SQL, [$doctorId]);
    }

    /**
     * Locks the calendars of several doctors, always in id order, so two writers never wait for each other in a circle.
     *
     * @param  array<array-key, string>  $doctorIds
     * @return list<string> the ids, each once, in the order they were locked
     */
    public static function takeAll(array $doctorIds): array
    {
        $ids = array_values(array_unique(array_map(strtolower(...), $doctorIds)));
        sort($ids, SORT_STRING);
        foreach ($ids as $id) {
            self::take($id);
        }

        return $ids;
    }

    /**
     * For a save of the weekly plan, a leave or an exception: locks the calendar and refuses a page that is no longer the
     * latest. The version is compared after the lock, so of two saves from one page the second is refused.
     *
     * @throws StaleWrite
     */
    public static function check(string $doctorId, ?string $sent): int
    {
        $version = self::take($doctorId);
        if ($sent === null || preg_match(self::SENT, trim($sent, " \t\r\n"), $match) !== 1 || (int) $match[1] !== $version) {
            throw new StaleWrite;
        }

        return $version;
    }

    /** Gives the weekly plan its next version, after the writes of the save; returns it. */
    public static function raise(string $doctorId): int
    {
        self::insideTransaction('raise');

        return (int) DB::scalar('UPDATE doctor_calendars SET version = version + 1 WHERE doctor_id = ?::uuid RETURNING version', [$doctorId]);
    }

    private static function insideTransaction(string $method): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException("CalendarLock::{$method}() must run inside the transaction that changes the calendar.");
        }
    }
}
