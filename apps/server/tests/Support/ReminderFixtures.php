<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Booking\Actions\Booking\MoveBooking;
use App\Modules\Booking\Models\Booking;
use Closure;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/** What the tests of the reminders share (plan-WP-15 decisions 12 to 15): a minute of the clock, what was told, many bookings at once. */
final class ReminderFixtures
{
    public const string DAY = 'booking.reminder_day';

    public const string HOUR = 'booking.reminder_hour';

    public const string SOON = 'booking.reminder_soon';

    /** One run of the clock, in a request of its own; the jobs it hands out run at once (queue `sync`). */
    public static function minute(): void
    {
        app()->forgetScopedInstances();
        Artisan::call('reminders:run');
    }

    /** The clock of the app stands at this time of Dhaka, and runs once. */
    public static function at(string $dhaka): void
    {
        test()->clock->set(DhakaTime::fromDhaka($dhaka));
        self::minute();
    }

    /** @return list<string> the reminders this login got, oldest first */
    public static function told(User $user): array
    {
        return DB::table('notifications')->where('user_id', $user->id)->where('template_key', 'like', 'booking.reminder%')->orderBy('created_at')->orderBy('id')->pluck('template_key')->all();
    }

    /** @return list<string> the logins that got the SMS of this reminder */
    public static function texted(string $key): array
    {
        return DB::table('message_logs')->where('channel', 'sms')->where('template_key', $key)->orderBy('created_at')->orderBy('id')->pluck('user_id')->all();
    }

    public static function move(User $user, Booking $booking, string $slotId): Booking
    {
        app()->forgetScopedInstances();
        $moved = app(MoveBooking::class)->handle($user, $booking->person_id, $booking->id, $slotId, MyBookingFixtures::version($booking->id));
        app()->forgetScopedInstances();

        return $moved;
    }

    /** How many statements $work sends. */
    public static function statements(Closure $work): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $work();
        $sent = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $sent;
    }

    /**
     * $count more confirmed bookings like this one, each of a person with a login of their own, at this start. Written by the database
     * itself, past the triggers: a booking the usual way takes a tenth of a second.
     *
     * @return list<string> their ids
     */
    public static function many(Booking $like, int $count, string $start): array
    {
        $at = DhakaTime::fromDhaka($start)->format('Y-m-d H:i:sP');
        DB::statement('DROP TABLE IF EXISTS made');
        DB::statement('CREATE TEMP TABLE made AS SELECT n, uuidv7() AS user_id, uuidv7() AS person_id, uuidv7() AS booking_id, uuidv7() AS slot_id FROM generate_series(1, ?::int) n', [$count]);
        DB::statement('SET session_replication_role = replica');
        try {
            DB::insert("INSERT INTO users (id, account_kind, email) SELECT user_id, 'patient', 'many-' || user_id || '@example.test' FROM made");
            $copy = function (string $table, string $where, string $bind, string $over): void {
                DB::insert("INSERT INTO {$table} SELECT (jsonb_populate_record(one, {$over})).* FROM {$table} one, made WHERE one.{$where} = ?", [$bind]);
            };
            $copy('persons', 'id', $like->person_id, "jsonb_build_object('id', made.person_id, 'user_id', made.user_id, 'created_by', made.user_id)");
            $copy('bookings', 'id', $like->id, "jsonb_build_object('id', made.booking_id, 'number', 'MANY-' || made.booking_id, 'person_id', made.person_id, 'booked_by_user_id', made.user_id, 'slot_id', made.slot_id, 'scheduled_start', '{$at}'::timestamptz, 'danger_check_id', NULL)");
            $copy('consults', 'booking_id', $like->id, "jsonb_build_object('id', uuidv7(), 'booking_id', made.booking_id, 'person_id', made.person_id)");
            DB::insert("INSERT INTO booking_status_history SELECT (jsonb_populate_record(one, jsonb_build_object('id', uuidv7(), 'booking_id', made.booking_id))).* FROM booking_status_history one, made WHERE one.booking_id = ? AND one.to_status = 'confirmed'", [$like->id]);
        } finally {
            DB::statement('SET session_replication_role = origin');
        }

        return DB::table('made')->orderBy('n')->pluck('booking_id')->all();
    }
}
