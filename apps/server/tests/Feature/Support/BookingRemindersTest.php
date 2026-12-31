<?php

declare(strict_types=1);

use App\Core\Notify\Contracts\ReminderRound;
use App\Core\Notify\Models\Notification;
use App\Core\Notify\SmsByNotice;
use App\Models\User;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\Person;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\BookingsToRemind;
use App\Modules\Support\Reminders\BookingReminders;
use App\Modules\Support\Reminders\RemindOfBookings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\IndexPlan;
use Tests\Support\MessageFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\ReminderFixtures;

/*
 * plan-WP-15 decision 12: a day, an hour and ten minutes before a consult its people are told, each once, read from the booking in the
 * minute it is due. Nobody hears of a consult that was moved, cancelled or hidden, or of a person they no longer stand beside.
 */

beforeEach(function (): void {
    // Noon of 15 January in Dhaka; the consult is on the 17th at nine.
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = CalendarFixtures::doctor();
    $this->slot = BookingFixtures::slot($this->doctor, '2027-01-17 09:00');
});

function remBooking(): Booking
{
    return MyBookingFixtures::paid(test()->user, test()->person->id, test()->slot);
}

/** The office has switched on the SMS of all three; as it comes, only the hour has one. */
function remSmsForAll(): void
{
    MessageFixtures::setting(SmsByNotice::KEY, ['reminder_minutes' => [1440, 60, 10]]);
}

/** @return array{0: array{0: User, 1: Person}, 1: array{0: User, 1: Person}, 2: Person} mother, father and their child */
function remFamily(): array
{
    [$mother, $father] = [BookingFixtures::signedUp(), PeopleFixtures::patient('Karim Uddin')];
    $child = BookingFixtures::child($mother[1]);
    PeopleFixtures::adult(FamilyGroup::query()->where('holder_user_id', $mother[0]->id)->sole(), $father[1]);
    app()->forgetScopedInstances();

    return [$mother, $father, $child];
}

it('tells a day, an hour and ten minutes before, each once, and nothing in between or afterwards', function (): void {
    remSmsForAll();
    remBooking();
    foreach (['2027-01-16 08:59' => [], '2027-01-16 09:00' => [ReminderFixtures::DAY], '2027-01-16 09:01' => [], '2027-01-16 09:14' => [], '2027-01-17 07:59' => [],
        '2027-01-17 08:00' => [ReminderFixtures::HOUR], '2027-01-17 08:01' => [], '2027-01-17 08:49' => [], '2027-01-17 08:50' => [ReminderFixtures::SOON], '2027-01-17 08:51' => [],
        '2027-01-17 09:00' => [], '2027-01-17 09:01' => []] as $at => $new) {
        $before = ReminderFixtures::told($this->user);
        ReminderFixtures::at($at);
        expect(ReminderFixtures::told($this->user))->toBe([...$before, ...$new], $at);
    }

    foreach ([ReminderFixtures::DAY, ReminderFixtures::HOUR, ReminderFixtures::SOON] as $key) {
        expect(ReminderFixtures::texted($key))->toBe([$this->user->id], $key);
    }
});

it('sends an SMS only for the marks the office switched on: as it comes, the hour', function (): void {
    remBooking();
    foreach (['2027-01-16 09:00', '2027-01-17 08:00', '2027-01-17 08:50'] as $at) {
        ReminderFixtures::at($at);
    }

    expect(ReminderFixtures::told($this->user))->toHaveCount(3)
        ->and(array_map(ReminderFixtures::texted(...), [ReminderFixtures::DAY, ReminderFixtures::HOUR, ReminderFixtures::SOON]))->toBe([[], [$this->user->id], []]);
});

it('says the doctor, the date and the time in Dhaka, the hours of the booking and the minutes that are left, and leads to the booking', function (): void {
    $booking = remBooking();
    ReminderFixtures::at('2027-01-16 09:02');
    ReminderFixtures::at('2027-01-17 08:00');
    ReminderFixtures::at('2027-01-17 08:52');
    $texts = DB::table('notifications')->where('user_id', $this->user->id)->where('template_key', 'like', 'booking.reminder%')->orderBy('created_at')->get();
    $said = $texts->mapWithKeys(fn (object $row): array => [$row->template_key => Notification::query()->findOrFail($row->id)->body_enc]);

    expect($said[ReminderFixtures::DAY])->toContain('17/01/2027')->toContain('Dr. Calendar')->toContain((string) $booking->rules['lastHours'])
        ->and($said[ReminderFixtures::HOUR])->toContain('Dr. Calendar')
        ->and($said[ReminderFixtures::SOON])->toContain('8')->not->toContain('{{')
        ->and(json_decode($texts[0]->data, true))->toEqual(['type' => 'booking', 'id' => $booking->id])
        ->and($texts->pluck('person_id')->unique()->all())->toBe([$this->person->id]);
});

it('follows a consult that is moved: no reminder of the old time, one of the new', function (string $to, array $minutes): void {
    $booking = remBooking();
    ReminderFixtures::move($this->user, $booking, BookingFixtures::slot($this->doctor, $to));
    foreach ($minutes as $at => $told) {
        ReminderFixtures::at($at);
        expect(count(ReminderFixtures::told($this->user)))->toBe($told, $at);
    }
})->with([
    'to an earlier day' => ['2027-01-16 20:00', ['2027-01-15 20:00' => 1, '2027-01-16 09:00' => 1, '2027-01-16 19:00' => 2]],
    'to a later day' => ['2027-01-19 11:00', ['2027-01-16 09:00' => 0, '2027-01-17 08:00' => 0, '2027-01-18 11:00' => 1, '2027-01-19 10:00' => 2]],
]);

it('tells again when a consult that was told is moved to another time, and not again when it comes back', function (): void {
    $booking = remBooking();
    ReminderFixtures::at('2027-01-16 09:00');
    $later = BookingFixtures::slot($this->doctor, '2027-01-18 09:30');
    ReminderFixtures::move($this->user, $booking, $later);
    ReminderFixtures::at('2027-01-16 09:03');
    expect(ReminderFixtures::told($this->user))->toBe([ReminderFixtures::DAY]);
    // Back to the old time, inside the minutes the clock makes good: it was told of this time already.
    ReminderFixtures::move($this->user, $booking->refresh(), $this->slot);
    ReminderFixtures::at('2027-01-16 09:06');
    expect(ReminderFixtures::told($this->user))->toBe([ReminderFixtures::DAY]);
    ReminderFixtures::at('2027-01-17 08:00');
    expect(ReminderFixtures::told($this->user))->toBe([ReminderFixtures::DAY, ReminderFixtures::HOUR]);
});

it('does not tell again when another doctor takes the consult at the same time, and names that one from then on', function (): void {
    $booking = remBooking();
    ReminderFixtures::at('2027-01-16 09:00');
    $other = CalendarFixtures::doctor();
    DB::table('doctors')->where('id', $other)->update(['full_name' => 'Dr. Second']);
    $slot = BookingFixtures::slot($other, '2027-01-17 09:00');
    // Past the guards of the slots: nothing in the code does this yet.
    DB::statement('SET session_replication_role = replica');
    DB::table('bookings')->where('id', $booking->id)->update(['doctor_id' => $other, 'slot_id' => $slot]);
    DB::statement('SET session_replication_role = origin');
    ReminderFixtures::at('2027-01-16 09:01');
    expect(ReminderFixtures::told($this->user))->toBe([ReminderFixtures::DAY]);
    ReminderFixtures::at('2027-01-17 08:00');

    expect(Notification::query()->where('user_id', $this->user->id)->where('template_key', ReminderFixtures::HOUR)->sole()->body_enc)->toContain('Dr. Second');
});

it('gives a consult that went away and came back before its mark the reminder it would have had', function (): void {
    remSmsForAll();
    $booking = remBooking();
    ReminderFixtures::move($this->user, $booking, BookingFixtures::slot($this->doctor, '2027-01-20 09:00'));
    ReminderFixtures::move($this->user, $booking->refresh(), $this->slot);
    ReminderFixtures::at('2027-01-16 09:00');

    expect(ReminderFixtures::told($this->user))->toBe([ReminderFixtures::DAY])->and(ReminderFixtures::texted(ReminderFixtures::DAY))->toBe([$this->user->id]);
});

it('says nothing of a consult that is cancelled, not paid, or whose doctor cannot come', function (Closure $change): void {
    $booking = remBooking();
    $change($booking);
    foreach (['2027-01-16 09:00', '2027-01-17 08:00', '2027-01-17 08:50'] as $at) {
        ReminderFixtures::at($at);
    }

    expect(ReminderFixtures::told($this->user))->toBe([]);
})->with([
    'cancelled' => [fn (Booking $booking) => MyBookingFixtures::cancel(test()->user, $booking->id, 10000)],
    'the doctor cannot come' => [fn (Booking $booking) => DB::table('bookings')->where('id', $booking->id)->update(['doctor_out_since' => now()])],
]);

it('says nothing of a time that is only held', function (): void {
    BookingFixtures::held($this->user, $this->person->id, $this->slot);
    ReminderFixtures::at('2027-01-16 09:00');

    expect(ReminderFixtures::told($this->user))->toBe([]);
});

it('does not remind of a mark that had passed when it was booked', function (): void {
    $this->clock->set(CarbonImmutable::parse('2027-01-16 09:05', 'Asia/Dhaka')->utc());
    remBooking();
    ReminderFixtures::minute();
    expect(ReminderFixtures::told($this->user))->toBe([]);
    ReminderFixtures::at('2027-01-17 08:00');

    expect(ReminderFixtures::told($this->user))->toBe([ReminderFixtures::HOUR]);
});

it('makes a clock good that stood still for 14 minutes, and leaves out what would come at a wrong time', function (string $at, array $told): void {
    remBooking();
    ReminderFixtures::at($at);

    expect(ReminderFixtures::told($this->user))->toBe($told);
})->with([
    'a day, 14 minutes late' => ['2027-01-16 09:14', [ReminderFixtures::DAY]],
    'a day, 16 minutes late' => ['2027-01-16 09:16', []],
    'an hour, 14 minutes late' => ['2027-01-17 08:14', [ReminderFixtures::HOUR]],
    'an hour, 16 minutes late' => ['2027-01-17 08:16', []],
    'ten minutes, 4 late' => ['2027-01-17 08:54', [ReminderFixtures::SOON]],
    'ten minutes, 6 late' => ['2027-01-17 08:56', []],
]);

it('does not say "tomorrow" of today, when a late clock has passed midnight', function (): void {
    $this->slot = BookingFixtures::slot($this->doctor, '2027-01-17 23:55');
    remBooking();
    ReminderFixtures::at('2027-01-17 00:03');

    expect(ReminderFixtures::told($this->user))->toBe(['booking.reminder'])->and(ReminderFixtures::texted('booking.reminder'))->toBe([]);
    ReminderFixtures::at('2027-01-17 00:04');
    expect(ReminderFixtures::told($this->user))->toHaveCount(1);
});

it('tells a mark without words of its own in the app alone, with the date and the time, and reports nothing', function (): void {
    Exceptions::fake();
    MessageFixtures::setting('reminders.before_consult_minutes', [1440, 30]);
    remBooking();
    ReminderFixtures::at('2027-01-17 08:00');
    expect(ReminderFixtures::told($this->user))->toBe([]);
    ReminderFixtures::at('2027-01-17 08:30');
    ReminderFixtures::at('2027-01-17 08:31');

    $notice = Notification::query()->where('user_id', $this->user->id)->where('template_key', 'booking.reminder')->sole();
    expect($notice->body_enc)->toContain('17/01/2027')->not->toContain('{{')
        ->and(DB::table('message_logs')->where('template_key', 'booking.reminder')->count())->toBe(0);
    Exceptions::assertNothingReported();
});

it('tells everybody on the side of the person, and sends one SMS', function (): void {
    [$mother, $father, $child] = remFamily();
    MyBookingFixtures::paid($father[0], $child->id, $this->slot);
    ReminderFixtures::at('2027-01-17 08:00');

    expect(ReminderFixtures::told($mother[0]))->toBe([ReminderFixtures::HOUR])->and(ReminderFixtures::told($father[0]))->toBe([ReminderFixtures::HOUR])
        ->and(ReminderFixtures::texted(ReminderFixtures::HOUR))->toBe([$father[0]->id]);
});

it('tells a caregiver only with the scope of the bookings, and nobody whose part in it has ended', function (): void {
    $caregiver = BookingFixtures::caregiver($this->person, ['bookings']);
    $gone = BookingFixtures::caregiver($this->person, ['bookings']);
    $other = BookingFixtures::caregiver($this->person, ['payments']);
    remBooking();
    ReminderFixtures::at('2027-01-16 09:00');
    DB::table('access_grants')->where('grantee_id', $gone->id)->update(['revoked_at' => now()]);
    DB::table('caregiver_links')->where('caregiver_user_id', $gone->id)->update(['status' => 'revoked', 'revoked_at' => now()]);
    ReminderFixtures::at('2027-01-17 08:00');

    expect(ReminderFixtures::told($caregiver))->toBe([ReminderFixtures::DAY, ReminderFixtures::HOUR])
        ->and(ReminderFixtures::told($gone))->toBe([ReminderFixtures::DAY])
        ->and(ReminderFixtures::told($other))->toBe([]);
});

it('tells no parent who has left the family', function (): void {
    [$mother, $father, $child] = remFamily();
    MyBookingFixtures::paid($father[0], $child->id, $this->slot);
    DB::table('family_members')->where('person_id', $father[1]->id)->update(['left_at' => now()]);
    ReminderFixtures::at('2027-01-17 08:00');

    expect(ReminderFixtures::told($father[0]))->toBe([])->and(ReminderFixtures::told($mother[0]))->toBe([ReminderFixtures::HOUR])
        ->and(ReminderFixtures::texted(ReminderFixtures::HOUR))->toBe([$mother[0]->id]);
});

it('tells nobody from whom the consult is hidden, and still tells the others', function (): void {
    $caregiver = BookingFixtures::caregiver($this->person, ['bookings']);
    $booking = MyBookingFixtures::paid($caregiver, $this->person->id, $this->slot);
    MyBookingFixtures::hide($booking, $caregiver);
    ReminderFixtures::at('2027-01-17 08:00');

    expect(ReminderFixtures::told($caregiver))->toBe([])->and(ReminderFixtures::told($this->user))->toBe([ReminderFixtures::HOUR])
        ->and(ReminderFixtures::texted(ReminderFixtures::HOUR))->toBe([$this->user->id]);
});

it('tells nobody about a person who is switched off', function (): void {
    remBooking();
    DeletionFixtures::off($this->person, $this->user);
    ReminderFixtures::at('2027-01-17 08:00');

    expect(ReminderFixtures::told($this->user))->toBe([]);
});

it('leaves nothing behind when a worker dies, and the next minute tells everybody once', function (): void {
    $caregiver = BookingFixtures::caregiver($this->person, ['bookings']);
    $booking = remBooking();
    $this->clock->set(CarbonImmutable::parse('2027-01-17 08:00', 'Asia/Dhaka')->utc());
    try {
        DB::transaction(function () use ($booking): void {
            app(BookingReminders::class)->tell(60, [$booking->id]);
            throw new RuntimeException('killed before the commit');
        });
    } catch (RuntimeException) {
    }
    expect(ReminderFixtures::told($this->user))->toBe([])->and(DB::table('notice_keys')->where('key', 'like', 'booking.reminder%')->count())->toBe(0);

    ReminderFixtures::at('2027-01-17 08:01');
    ReminderFixtures::at('2027-01-17 08:02');
    expect(ReminderFixtures::told($this->user))->toBe([ReminderFixtures::HOUR])->and(ReminderFixtures::told($caregiver))->toBe([ReminderFixtures::HOUR])
        ->and(ReminderFixtures::texted(ReminderFixtures::HOUR))->toBe([$this->user->id]);
});

it('tells the others when the notice of one login cannot be written, and that login a minute later', function (): void {
    $caregiver = BookingFixtures::caregiver($this->person, ['bookings']);
    remBooking();
    Exceptions::fake();
    $broken = true;
    DB::listen(function (object $query) use (&$broken): void {
        if ($broken && str_starts_with($query->sql, 'insert into "notifications"') && in_array(test()->user->id, $query->bindings, true)) {
            throw new LogicException('this row is refused');
        }
    });
    ReminderFixtures::at('2027-01-17 08:00');
    expect(ReminderFixtures::told($this->user))->toBe([])->and(ReminderFixtures::told($caregiver))->toBe([ReminderFixtures::HOUR]);
    Exceptions::assertReported(LogicException::class);
    $broken = false;
    ReminderFixtures::at('2027-01-17 08:01');

    expect(ReminderFixtures::told($this->user))->toBe([ReminderFixtures::HOUR])->and(ReminderFixtures::told($caregiver))->toBe([ReminderFixtures::HOUR]);
});

it('keeps no booking from its reminder because another one is broken', function (): void {
    $booking = remBooking();
    ReminderFixtures::many($booking, 2, '2027-01-17 09:00');
    DB::table('bookings')->where('id', $booking->id)->update(['rules' => '{}']);
    Exceptions::fake();
    ReminderFixtures::at('2027-01-16 09:00');

    expect(ReminderFixtures::told($this->user))->toBe([])->and(DB::table('notifications')->where('template_key', ReminderFixtures::DAY)->count())->toBe(2);
    Exceptions::assertReportedCount(1);
});

it('asks the bookings with as many statements for sixty as for one, and hands out nothing that was told', function (): void {
    $booking = remBooking();
    $this->clock->set(CarbonImmutable::parse('2027-01-17 08:00', 'Asia/Dhaka')->utc());
    Queue::fake();
    $hold = fn (array $ids): int => ReminderFixtures::statements(fn () => DB::transaction(fn () => app(BookingsToRemind::class)->hold($ids)));
    $handOut = fn (): int => ReminderFixtures::statements(fn () => app(BookingReminders::class)->handOut());
    // The settings are read before anything is counted.
    app(BookingReminders::class)->handOut();
    [$one, $oneHeld] = [$handOut(), $hold([$booking->id])];
    $ids = [$booking->id, ...ReminderFixtures::many($booking, 59, '2027-01-17 09:00')];

    expect($handOut())->toBe($one)->and($hold($ids))->toBe($oneHeld)->toBeLessThanOrEqual(18);
    Queue::fake();
    app(BookingReminders::class)->handOut();
    $handed = Queue::pushed(RemindOfBookings::class);
    expect($handed->pluck('mark')->unique()->all())->toBe([60])->and($handed->pluck('bookingIds')->flatten()->sort()->values()->all())->toBe(collect($ids)->sort()->values()->all());
    $handed->each(fn (RemindOfBookings $job) => app()->call([$job, 'handle']));
    expect(DB::table('notifications')->where('template_key', ReminderFixtures::HOUR)->count())->toBe(60);
    Queue::fake();
    $this->clock->advance('1 minute');
    app(BookingReminders::class)->handOut();
    Queue::assertNothingPushed();
});

it('finds the bookings of a minute, their history and the keys by an index', function (): void {
    $booking = remBooking();
    $seen = [];
    DB::listen(function (object $query) use (&$seen): void {
        $seen[] = [$query->sql, $query->bindings];
    });
    ReminderFixtures::at('2027-01-17 08:00');
    $plan = function (string $part) use (&$seen): string {
        [$sql, $bindings] = collect($seen)->first(fn (array $one): bool => str_contains($one[0], $part)) ?? throw new LogicException("no statement with {$part}");

        return IndexPlan::of($sql, array_map(fn (mixed $value): mixed => $value instanceof DateTimeInterface ? $value->format('Y-m-d H:i:s.uP') : $value, $bindings));
    };

    expect($booking->id)->toBeString()
        ->and($plan('order by "scheduled_start" asc'))->toContain('Index Cond: ((scheduled_start >= ')
        ->and($plan('min(step.changed_at)'))->toContain('booking_status_history_')->toContain('booking_moves_')
        ->and($plan('FROM notice_keys WHERE key = ANY'))->toContain('notice_keys_pkey');
});

it('is one of the rounds of the clock, which runs every minute and keeps going when one round breaks', function (): void {
    remBooking();
    Exceptions::fake();
    app()->bind('test.broken_round', fn (): ReminderRound => new class implements ReminderRound
    {
        public function handOut(): void
        {
            throw new LogicException('this round is broken');
        }
    });
    app()->tag(['test.broken_round'], ReminderRound::TAG);
    ReminderFixtures::at('2027-01-17 08:00');

    expect(ReminderFixtures::told($this->user))->toBe([ReminderFixtures::HOUR]);
    // The list speaks UTC: 21:20 is twenty past three in Dhaka.
    Artisan::call('schedule:list');
    expect(Artisan::output())->toMatch('/\* +\* +\* +\* +\* +php artisan reminders:run/')->toMatch('/20 +21 +\* +\* +\* +php artisan messages:end-old/');
});
