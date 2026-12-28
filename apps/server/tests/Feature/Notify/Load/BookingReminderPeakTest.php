<?php

declare(strict_types=1);

use App\Core\Notify\Jobs\SendMessage;
use App\Modules\Booking\Support\BookingsToRemind;
use App\Modules\Support\Reminders\BookingReminders;
use App\Modules\Support\Reminders\RemindOfBookings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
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
    $line = Queue::pushed(RemindOfBookings::class)->all();
    [$read, $readMs] = $timed(fn () => DB::transaction(fn () => app(BookingsToRemind::class)->hold($ids)));
    // As production has it: three workers, and a clock that hands out again every minute what is not told yet.
    [$firstRound, $jobs, $doubles, $most, $longest, $toldMs, $minutes, $told] = [count($line), 0, 0, count($line), 0.0, 0.0, 0, 0];
    DB::listen(function () use (&$told): void {
        $told++;
    });
    // No trick for a better number: a worker never has these savepoints, because each batch is a real transaction there and ends. In
    // the one transaction of a test each batch is a savepoint that Laravel never closes, and PostgreSQL walks through all open ones
    // for every row it looks at: the next look took 3.7 s, really committed 1.1 s. So they are closed after each job.
    $open = 0;
    Event::listen(TransactionBeginning::class, function () use (&$open): void {
        $open += DB::transactionLevel() === 2 ? 1 : 0;
    });
    while ($line !== []) {
        Queue::fake([SendMessage::class]);
        for ($left = 3 * 60_000.0; $left > 0 && $line !== [];) {
            $job = array_shift($line);
            $began = hrtime(true);
            // Through the queue `sync`, with its events: what Notifier keeps for one job lives between them.
            dispatch_sync($job);
            $took = (hrtime(true) - $began) / 1e6;
            [$left, $toldMs, $longest, $jobs] = [$left - $took, $toldMs + $took, max($longest, $took), $jobs + 1];
            for (; $open > 0; $open--) {
                DB::unprepared('RELEASE SAVEPOINT trans2');
            }
        }
        $minutes++;
        if ($line !== []) {
            $this->clock->advance('1 minute');
            Queue::fake();
            app(BookingReminders::class)->handOut();
            $again = Queue::pushed(RemindOfBookings::class)->all();
            $doubles += count($again);
            $line = [...$line, ...$again];
            $most = max($most, count($line));
        }
    }
    Queue::fake();
    [$again, $againMs] = $timed(fn () => app(BookingReminders::class)->handOut());
    fwrite(STDERR, sprintf("\n%d bookings: handed out with %d statements in %.0f ms; read at once with %d statements in %.0f ms; told by %d jobs with %d statements in %.0f ms of work, the longest %.0f ms; ".
        "with three workers done in minute %d, at most %d jobs in the line, %d of them handed out twice; the next minute %d statements in %.0f ms\n",
        $count, $handOut, $handOutMs, $read, $readMs, $jobs, $told, $toldMs, $longest, $minutes, $most, $doubles, $again, $againMs));

    expect(DB::table('notifications')->where('template_key', ReminderFixtures::HOUR)->distinct()->count('user_id'))->toBe($count)
        ->and(DB::table('notifications')->where('template_key', ReminderFixtures::HOUR)->count())->toBe($count);
    Queue::assertNothingPushed();
    // The jobs of one minute and once more those that were not done by the next one, never a third round.
    expect($most)->toBeLessThanOrEqual(2 * $firstRound);
})->with([1, 500, 5000]);
