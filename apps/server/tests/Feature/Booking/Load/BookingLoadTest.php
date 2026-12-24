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
 * the slowest 5 % come within 300 ms. It measures the machine as well, so it runs by hand and never beside other tests:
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
 * One patient in a process and a connection of its own: ready, waits for the bell, books, says how long it took. It ends with
 * SIGKILL, so the connections it inherited are not closed under the parent.
 *
 * @return resource
 */
function load12_child(string $userId, string $personId, TimeOrder $order, float $bell): mixed
{
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP) ?: throw new RuntimeException('no socket pair');
    if (pcntl_fork() !== 0) {
        fclose($pair[1]);

        return $pair[0];
    }
    $inherited = array_map(fn ($connection): array => [$connection->getRawPdo(), $connection->getRawReadPdo()], DB::getConnections());
    $answer = ['ms' => 0.0, 'error' => 'no answer'];
    try {
        config(['database.connections.load12' => config('database.connections.pgsql')]);
        DB::setDefaultConnection('load12');
        app()->forgetScopedInstances();
        $user = User::query()->findOrFail($userId);
        $book = app(BookConsult::class);
        if (($wait = $bell - microtime(true)) <= 0) {
            throw new RuntimeException('the bell rang before this patient was ready');
        }
        usleep((int) ($wait * 1_000_000));
        $from = hrtime(true);
        $outcome = RacePair::outcome(fn (): string => $book->handle($user, $personId, $order)->id);
        $answer = ['ms' => (hrtime(true) - $from) / 1_000_000, 'error' => $outcome['error']];
    } catch (Throwable $e) {
        $answer['error'] = $e->getMessage();
    } finally {
        fwrite($pair[1], json_encode($answer, JSON_THROW_ON_ERROR));
        fflush($pair[1]);
        posix_kill(posix_getpid(), SIGKILL);
    }
    exit(1); // not reached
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
            $orders[] = [$user->id, $person->id, BookingFixtures::order($user, $person->id, $slots[$i % LOAD12_TIMES])];
        }

        return $orders;
    });
    $bell = microtime(true) + 8;
    $sockets = array_map(fn (array $order) => load12_child(...[...$order, $bell]), $orders);
    $answers = array_map(fn ($socket): array => json_decode((string) stream_get_contents($socket), true, flags: JSON_THROW_ON_ERROR), $sockets);
    while (pcntl_waitpid(-1, $status, WNOHANG) > 0) {
    }

    $errors = array_count_values(array_map(fn (array $one): string => $one['error'] ?? 'booked', $answers));
    $ms = array_column($answers, 'ms');
    sort($ms);
    $at = fn (float $share): float => round($ms[(int) ceil($share * count($ms)) - 1], 1);
    fwrite(STDERR, sprintf("\n50 patients, 10 times: median %.1f ms, 95 %% within %.1f ms, slowest %.1f ms; %s\n", $at(0.5), $at(0.95), $at(1.0), json_encode($errors)));

    expect($errors)->toEqualCanonicalizing(['booked' => LOAD12_TIMES, 'slot_taken' => LOAD12_PATIENTS - LOAD12_TIMES])
        ->and($this->pair->on(fn (): int => DB::table('bookings')->where('status', 'pending_payment')->count()))->toBe(LOAD12_TIMES)
        ->and($at(0.95))->toBeLessThan(300.0);
})->group('load');
