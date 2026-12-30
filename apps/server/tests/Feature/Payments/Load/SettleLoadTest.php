<?php

declare(strict_types=1);

use App\Core\Time\TestClock;
use App\Modules\Payments\Models\Payment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\RacePair;

/*
 * plan-WP-13, "Proof": the money of 50 patients is settled at one moment. Every payment writes the same two balance rows (clearing account,
 * consult revenue), one after the other, so this is the ceiling of the whole house: it prints how many a second. No taka may be lost and no
 * settle may fail, however fast the machine is. It measures the machine as well, so it runs by hand and never beside other tests.
 *
 * Each process settles its payment once before the bell, and that is rolled back: a new process loads its classes and opens its connection
 * in its first one, which a running worker did long ago (as in BookingLoadTest).
 *
 *   DORODI_LOAD=1 php artisan test tests/Feature/Payments/Load
 */

const LOAD13_PAYMENTS = 50;

beforeEach(function (): void {
    if (getenv('DORODI_LOAD') !== '1') {
        $this->markTestSkipped('measures the machine: run by hand with DORODI_LOAD=1');
    }
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    Queue::fake();
    $this->pair = new RacePair;
});

afterEach(function (): void {
    if (isset($this->pair)) {
        $this->pair->on(fn () => DB::table('ledger_balances')->delete());
        $this->pair->down();
    }
});

/**
 * One worker in a process and a connection of its own: rehearses, waits for the bell, settles, says when it began and ended. It ends with
 * SIGKILL, so the connections it inherited are not closed under the parent.
 *
 * @return resource
 */
function load13_child(string $paymentId, float $bell): mixed
{
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP) ?: throw new RuntimeException('no socket pair');
    if (pcntl_fork() !== 0) {
        fclose($pair[1]);

        return $pair[0];
    }
    // Kept, so that they are not closed under the parent.
    $inherited = array_map(fn ($connection): array => [$connection->getRawPdo(), $connection->getRawReadPdo()], DB::getConnections());
    $answer = ['from' => 0.0, 'to' => 0.0, 'end' => 'no answer'];
    try {
        config(['database.connections.load13' => config('database.connections.pgsql')]);
        DB::setDefaultConnection('load13');
        DB::beginTransaction();
        Pay::check($paymentId);
        DB::rollBack();
        if (($wait = $bell - microtime(true)) <= 0) {
            throw new RuntimeException('the bell rang before this worker was ready');
        }
        usleep((int) ($wait * 1_000_000));
        $from = microtime(true);
        $outcome = RacePair::outcome(fn (): string => Pay::check($paymentId)->status);
        $answer = ['from' => $from, 'to' => microtime(true), 'end' => $outcome['error'] ?? $outcome['value']];
    } catch (Throwable $e) {
        $answer['end'] = $e->getMessage();
    } finally {
        fwrite($pair[1], json_encode($answer, JSON_THROW_ON_ERROR));
        fflush($pair[1]);
        posix_kill(posix_getpid(), SIGKILL);
    }
    exit(1); // not reached
}

it('settles the money of fifty patients at one moment', function (): void {
    $ids = $this->pair->committed(function (): array {
        BookingFixtures::shop();
        Pay::books();
        $ids = [];
        for ($i = 0; $i < LOAD13_PAYMENTS; $i++) {
            [$user, $person] = BookingFixtures::patient();
            $booking = Pay::booked($user, $person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00'));
            $ids[] = $id = (string) Pay::start($user, $booking->id)->paymentId;
            Pay::press($id);
        }

        return $ids;
    });
    $bell = microtime(true) + 15;
    $sockets = array_map(fn (string $id) => load13_child($id, $bell), $ids);
    $answers = array_map(fn ($socket): array => json_decode((string) stream_get_contents($socket), true, flags: JSON_THROW_ON_ERROR), $sockets);
    while (pcntl_waitpid(-1, $status, WNOHANG) > 0) {
    }

    $ends = array_count_values(array_column($answers, 'end'));
    $ms = array_map(static fn (array $one): float => ($one['to'] - $one['from']) * 1000, $answers);
    sort($ms);
    $seconds = max(array_column($answers, 'to')) - min(array_column($answers, 'from'));
    fwrite(STDERR, sprintf("\n50 settles at once: %.1f a second; median %.1f ms, 95 %% within %.1f ms, slowest %.1f ms; %s\n",
        LOAD13_PAYMENTS / $seconds, $ms[24], $ms[47], $ms[49], json_encode($ends)));

    expect($ends)->toBe(['paid' => LOAD13_PAYMENTS])
        ->and($this->pair->on(fn (): array => [
            Payment::query()->where('status', 'paid')->count(), DB::table('bookings')->where('status', 'confirmed')->count(), Pay::balances(),
        ]))->toBe([LOAD13_PAYMENTS, LOAD13_PAYMENTS, [1100 => 25000, 2100 => 20000, 4110 => 5000]]);
})->group('load');
