<?php

declare(strict_types=1);

use App\Core\Time\Clock;
use App\Core\Time\TestClock;
use App\Modules\Payments\Actions\Papers\IssuePaper;
use App\Modules\Payments\Enums\PaperKind;
use App\Modules\Payments\Models\Invoice;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Support\PaperNumbers;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\PaperFixtures as Papers;
use Tests\Support\RacePair;

/*
 * Two workers, two connections that commit (plan-WP-13 M15 and "Lock order" row 16): no number is used twice, none is left out, and one
 * basket has one paper, whoever is first and whoever dies.
 */

beforeEach(function (): void {
    TestClock::install('2027-01-15 06:00:00');
    Queue::fake();
    $this->pair = new RacePair;
    /** @return list<string> baskets of different people */
    $this->baskets = fn (int $count, int $fromWallet = 0): array => $this->pair->committed(static fn (): array => array_map(
        static fn (): string => Papers::bought(500, $fromWallet)->id, range(1, $count)));
    $this->issue = static fn (string $basketId): Closure => static function () use ($basketId): string {
        app()->forgetScopedInstances();

        return app(IssuePaper::class)->ofBasket($basketId)[0]->number;
    };
    /** @return list<string> */
    $this->numbers = fn (): array => $this->pair->on(static fn (): array => Invoice::query()->orderBy('number')->pluck('number')->all());
});

afterEach(function (): void {
    $this->pair->on(static function (): void {
        // No key of their own, so down() does not know them; and the database never lets a counter go.
        DB::statement('SET session_replication_role = replica');
        DB::table('invoice_number_counters')->delete();
        DB::table('ledger_balances')->delete();
        DB::statement('SET session_replication_role = DEFAULT');
    });
    $this->pair->down();
});

it('gives two baskets at the same moment two numbers, one after the other', function (string $level): void {
    [$one, $other] = ($this->baskets)(2);

    $answer = $this->pair->raceThenAgain($level, ($this->issue)($one), ($this->issue)($other));

    expect($answer)->toBe(['waited' => true, 'value' => 'RCT-2027-000002', 'error' => null])->and(($this->numbers)())->toBe(['RCT-2027-000001', 'RCT-2027-000002']);
})->with(RacePair::LEVELS);

it('gives one basket one paper, when the event comes twice at the same moment', function (string $level, int $fromWallet): void {
    [$basket] = ($this->baskets)(1, $fromWallet);

    $answer = $this->pair->raceThenAgain($level, ($this->issue)($basket), ($this->issue)($basket));

    expect($answer)->toBe(['waited' => true, 'value' => 'RCT-2027-000001', 'error' => null])->and(($this->numbers)())->toBe(['RCT-2027-000001']);
})->with(RacePair::LEVELS)->with(['paid at the bank' => 0, 'paid by the wallet alone' => 500]);

it('gives one refund one credit note, when the event comes twice at the same moment', function (string $level): void {
    [$basket] = ($this->baskets)(1);
    $refund = $this->pair->committed(static fn (): string => Papers::back($basket, 200)->id);
    $work = static function () use ($refund): ?string {
        app()->forgetScopedInstances();

        return app(IssuePaper::class)->ofRefund($refund)?->number;
    };

    $answer = $this->pair->raceThenAgain($level, $work, $work);

    expect($answer)->toBe(['waited' => true, 'value' => 'CRN-2027-000001', 'error' => null])->and(($this->numbers)())->toBe(['CRN-2027-000001', 'RCT-2027-000001']);
})->with(RacePair::LEVELS);

it('gives no number twice to two workers that both ask for one', function (string $level): void {
    $next = static fn (): string => app(PaperNumbers::class)->next(PaperKind::CreditNote, app(Clock::class)->now());

    $answer = $this->pair->raceThenAgain($level, $next, $next);

    expect($answer)->toBe(['waited' => true, 'value' => 'CRN-2027-000002', 'error' => null]);
})->with(RacePair::LEVELS);

it('takes back the number of a worker that dies, and gives it to the next', function (): void {
    [$dead, $next] = ($this->baskets)(2);

    $died = papers13_child(function () use ($dead): string {
        DB::beginTransaction();

        // It has its number and its lines. Now the power goes: no commit, and no rollback of ours.
        return ($this->issue)($dead)();
    });

    expect(papers13_answer($died))->toBe('RCT-2027-000001')->and($this->pair->on(($this->issue)($next)))->toBe('RCT-2027-000001')
        ->and($this->pair->on(($this->issue)($dead)))->toBe('RCT-2027-000002');
});

it('M15: twenty receipts at once: twenty numbers without a gap, although two in the middle fail', function (): void {
    $baskets = ($this->baskets)(20);
    [$wrong, $fails] = $this->pair->committed(static fn (): array => [Papers::bought(500, 0, [['doctor_service', 499, 'exempt']])->id, Papers::bought()->id]);
    $order = [...array_slice($baskets, 0, 10), $wrong, $fails, ...array_slice($baskets, 10)];
    $bell = microtime(true) + 3;

    $children = [];
    foreach ($order as $basket) {
        $children[] = papers13_child(function () use ($basket, $fails, $bell): string {
            DB::scalar('SELECT 1');
            usleep((int) max(0, ($bell - microtime(true)) * 1_000_000));

            return DB::transaction(function () use ($basket, $fails): string {
                $number = ($this->issue)($basket)();

                return $basket === $fails ? throw new RuntimeException('failed with the number in hand') : $number;
            });
        });
    }
    $answers = array_map(papers13_answer(...), $children);

    $given = array_values(array_filter($answers, static fn (string $answer): bool => str_starts_with($answer, 'RCT')));
    sort($given);
    $wanted = array_map(static fn (int $no): string => sprintf('RCT-2027-%06d', $no), range(1, 20));
    expect($given)->toBe($wanted)->and(($this->numbers)())->toBe($wanted)->and($answers[11])->toBe('failed with the number in hand')->and($answers[10])->toContain('add up to 499')
        ->and($this->pair->on(static fn (): array => Papers::counters()))->toBe(['receipt 2027' => 20]);
});

/**
 * A process with a connection of its own. It ends with SIGKILL, whatever it still holds, so nothing it inherited is closed under the parent.
 *
 * @return resource
 */
function papers13_child(Closure $work): mixed
{
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP) ?: throw new RuntimeException('no socket pair');
    if (pcntl_fork() !== 0) {
        fclose($pair[1]);

        return $pair[0];
    }
    $inherited = array_map(static fn ($connection): array => [$connection->getRawPdo(), $connection->getRawReadPdo()], DB::getConnections());
    $answer = 'no answer';
    try {
        config(['database.connections.papers13' => config('database.connections.pgsql')]);
        DB::setDefaultConnection('papers13');
        DB::statement("SET lock_timeout = '20s'");
        app()->forgetScopedInstances();
        $answer = $work();
    } catch (Throwable $e) {
        $answer = $e->getMessage();
    } finally {
        fwrite($pair[1], $answer);
        fflush($pair[1]);
        posix_kill(posix_getpid(), SIGKILL);
    }
    exit(1); // not reached
}

/** @param resource $child */
function papers13_answer(mixed $child): string
{
    $answer = (string) stream_get_contents($child);
    fclose($child);
    pcntl_wait($status);

    return $answer;
}
