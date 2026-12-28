<?php

declare(strict_types=1);

use App\Modules\Booking\Support\BookingsToRemind;
use App\Modules\Support\Reminders\BookingReminders;
use App\Modules\Support\Reminders\RemindOfBookings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\ReminderFixtures;

/*
 * plan-WP-15, the peak: 5,000 consults that start in one minute. How many statements and how long the reading takes for 1, 500 and
 * 5,000 of them, and that each is told once. By hand:  DORODI_LOAD=1 php artisan test tests/Feature/Notify/Load/BookingReminderPeakTest.php
 */

it('finds and tells the reminders of one minute', function (int $count): void {
    if (getenv('DORODI_LOAD') !== '1') {
        $this->markTestSkipped('takes minutes: run by hand with DORODI_LOAD=1');
    }
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    [$user, $person] = BookingFixtures::signedUp();
    $booking = MyBookingFixtures::paid($user, $person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00'));
    $ids = [$booking->id, ...($count > 1 ? ReminderFixtures::many($booking, $count - 1, '2027-01-17 09:00') : [])];
    foreach (['users', 'persons', 'bookings', 'consults', 'booking_status_history'] as $table) {
        DB::statement("ANALYZE {$table}");
    }
    $this->clock->set(CarbonImmutable::parse('2027-01-17 08:00', 'Asia/Dhaka')->utc());
    app()->forgetScopedInstances();
    Queue::fake();

    $timed = function (Closure $work): array {
        $began = hrtime(true);
        $statements = ReminderFixtures::statements($work);

        return [$statements, (hrtime(true) - $began) / 1e6];
    };
    [$handOut, $handOutMs] = $timed(fn () => app(BookingReminders::class)->handOut());
    $jobs = Queue::pushed(RemindOfBookings::class);
    [$read, $readMs] = $timed(fn () => DB::transaction(fn () => app(BookingsToRemind::class)->hold($ids)));
    $longest = 0.0;
    [$told, $toldMs] = $timed(function () use ($jobs, &$longest): void {
        foreach ($jobs as $job) {
            $began = hrtime(true);
            app()->call([$job, 'handle']);
            $longest = max($longest, (hrtime(true) - $began) / 1e6);
        }
    });
    Queue::fake();
    [$again, $againMs] = $timed(fn () => app(BookingReminders::class)->handOut());
    fwrite(STDERR, sprintf("\n%d bookings: handed out with %d statements in %.0f ms; read at once with %d statements in %.0f ms; told by %d jobs with %d statements in %.0f ms, the longest %.0f ms; the next minute %d statements in %.0f ms\n",
        $count, $handOut, $handOutMs, $read, $readMs, count($jobs), $told, $toldMs, $longest, $again, $againMs));

    expect(DB::table('notifications')->where('template_key', ReminderFixtures::HOUR)->distinct()->count('user_id'))->toBe($count)
        ->and(DB::table('notifications')->where('template_key', ReminderFixtures::HOUR)->count())->toBe($count);
    Queue::assertNothingPushed();
})->with([1, 500, 5000]);
