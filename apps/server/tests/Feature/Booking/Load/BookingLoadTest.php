<?php

declare(strict_types=1);

use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Booking\Actions\Booking\BookConsult;
use App\Modules\Booking\Support\TimeOrder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\RacePair;

/*
 * plan-WP-12, step 1: 50 patients book at one moment, 10 times for sale. Ten get one, forty hear it at once, and of the 50 answers
 * the slowest 5 % come within 300 ms. It measures the machine as well, so it runs by hand and never beside other tests.
 *
 * Each patient books once before the bell, a time of their own, and that is rolled back: a new process loads its classes and opens
 * its connection in its first booking, which a running server did long ago (26 Dec 2026: half within 772 ms cold, 364 ms warm).
 *
 *
 *   DORODI_LOAD=1 php artisan test tests/Feature/Booking/Load
 */

const LOAD12_PATIENTS = 50;
const LOAD12_TIMES = 10;

beforeEach(function (): void {
    if (getenv('DORODI_LOAD') !== '1') {
        $this->markTestSkipped('measures the machine: run by hand with DORODI_LOAD=1');
    }
    // Not FlowsFixtures::boot(): it writes the settings inside the transaction of the test, and the committed ones would wait for it.
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    Queue::fake();
    $this->pair = new RacePair;
});

afterEach(fn () => isset($this->pair) ? $this->pair->down() : null);

/**
 * One patient in a process and a connection of its own: rehearses, waits for the bell, books, says how long it took and how late it
 * began. It ends with SIGKILL, so the connections it inherited are not closed under the parent.
 *
 * @return resource
 */
function load12_child(string $userId, string $personId, TimeOrder $rehearsal, TimeOrder $order, float $bell): mixed
{
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP) ?: throw new RuntimeException('no socket pair');
    if (pcntl_fork() !== 0) {
        fclose($pair[1]);

        return $pair[0];
    }
    $inherited = array_map(fn ($connection): array => [$connection->getRawPdo(), $connection->getRawReadPdo()], DB::getConnections());
    $answer = ['ms' => 0.0, 'late' => 0.0, 'error' => 'no answer'];
    try {
        config(['database.connections.load12' => config('database.connections.pgsql')]);
        DB::setDefaultConnection('load12');
        load12_rehearse($userId, $personId, $rehearsal);
        // Nothing the rehearsal remembered (settings, access, audit) may help the booking that counts.
        app()->forgetScopedInstances();
        $user = User::query()->findOrFail($userId);
        $book = app(BookConsult::class);
        if (($wait = $bell - microtime(true)) <= 0) {
            throw new RuntimeException('the bell rang before this patient was ready');
        }
        usleep((int) ($wait * 1_000_000));
        $late = (microtime(true) - $bell) * 1000;
        $from = hrtime(true);
        $outcome = RacePair::outcome(fn (): string => $book->handle($user, $personId, $order)->id);
        $answer = ['ms' => (hrtime(true) - $from) / 1_000_000, 'late' => $late, 'error' => $outcome['error']];
    } catch (Throwable $e) {
        $answer['error'] = $e->getMessage();
    } finally {
        fwrite($pair[1], json_encode($answer, JSON_THROW_ON_ERROR));
        fflush($pair[1]);
        posix_kill(posix_getpid(), SIGKILL);
    }
    exit(1); // not reached
}

/** One whole booking that nobody sees: it must succeed, and it is rolled back with its hold, its rows and its locks. */
function load12_rehearse(string $userId, string $personId, TimeOrder $order): void
{
    app()->forgetScopedInstances();
    DB::beginTransaction();
    app(BookConsult::class)->handle(User::query()->findOrFail($userId), $personId, $order);
    DB::rollBack();
}

it('answers fifty patients who want ten times at one moment', function (): void {
    $orders = $this->pair->committed(function (): array {
        BookingFixtures::shop();
        $slots = [];
        for ($i = 0; $i < LOAD12_TIMES; $i++) {
            $slots[] = BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00');
        }
        $orders = [];
        for ($i = 0; $i < LOAD12_PATIENTS; $i++) {
            [$user, $person] = BookingFixtures::patient();
            $own = BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00');
            $order = BookingFixtures::order($user, $person->id, $slots[$i % LOAD12_TIMES]);
            $orders[] = [$user->id, $person->id, BookingFixtures::order($user, $person->id, $own, ['dangerCheckId' => $order->dangerCheckId]), $order];
        }

        return $orders;
    });
    $bell = microtime(true) + 12;
    $sockets = array_map(fn (array $order) => load12_child(...[...$order, $bell]), $orders);
    $answers = array_map(fn ($socket): array => json_decode((string) stream_get_contents($socket), true, flags: JSON_THROW_ON_ERROR), $sockets);
    while (pcntl_waitpid(-1, $status, WNOHANG) > 0) {
    }

    $errors = array_count_values(array_map(fn (array $one): string => $one['error'] ?? 'booked', $answers));
    $ms = array_column($answers, 'ms');
    sort($ms);
    $at = fn (float $share): float => round($ms[(int) ceil($share * count($ms)) - 1], 1);
    $late = round(max(array_column($answers, 'late')), 1);
    fwrite(STDERR, sprintf("\n50 patients, 10 times: median %.1f ms, 95 %% within %.1f ms, slowest %.1f ms; last one began %.1f ms after the bell; %s\n",
        $at(0.5), $at(0.95), $at(1.0), $late, json_encode($errors)));

    expect($errors)->toEqualCanonicalizing(['booked' => LOAD12_TIMES, 'slot_taken' => LOAD12_PATIENTS - LOAD12_TIMES])
        ->and($this->pair->on(fn (): int => DB::table('bookings')->where('status', 'pending_payment')->count()))->toBe(LOAD12_TIMES)
        ->and($late)->toBeLessThan(50.0, 'they did not all begin at the bell')
        ->and($at(0.95))->toBeLessThan(300.0);
})->group('load');
