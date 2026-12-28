<?php

declare(strict_types=1);

use App\Core\Notify\Models\Notification;
use App\Modules\Payments\Gateway\PaymentDiary;
use App\Modules\Payments\Gateway\PracticeButton;
use App\Modules\Payments\Gateway\PracticeGateway;
use App\Modules\Payments\Jobs\AskOpenPaymentsJob;
use App\Modules\Payments\Jobs\CheckPaymentJob;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentEvent;
use App\Modules\Payments\Support\CheckPlan;
use App\Modules\Payments\Support\MoneyNotices;
use App\Modules\Payments\Support\TranId;
use Carbon\CarbonInterval;
use Illuminate\Bus\UniqueLock;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\IndexPlan;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\SslCommerzFake as Bank;

uses(RefreshDatabase::class);

/*
 * When the bank is asked again (plan-WP-13 decision 12): after 2, 5, 15 and 60 minutes, every hour for a day, once a night for 7 days. A
 * payment is asked about until it is paid, also one that failed here, and also when a worker dies in the middle.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    $this->bank = Bank::boot();
    $this->begin = $this->clock->now();
    Queue::fake();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = CalendarFixtures::doctor();
    $this->book = fn (string $at): string => Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, $at))->id;
    $this->bookingId = ($this->book)('2027-01-17 09:00');
    $this->payment = Payment::query()->findOrFail(Pay::start($this->user, $this->bookingId)->paymentId);
    $this->bank->calls = [];
    $this->check = function (?string $id = null): Payment {
        app()->forgetScopedInstances();
        app()->call([new CheckPaymentJob($id ?? $this->payment->id), 'handle']);

        return $this->payment->refresh();
    };
    $this->ask = function (): array {
        Queue::fake();
        app()->forgetScopedInstances();
        app()->call([new AskOpenPaymentsJob, 'handle']);

        return Queue::pushed(CheckPaymentJob::class)->map(static fn (CheckPaymentJob $job): string => $job->paymentId)->all();
    };
    Sleep::fake();
    /** This many payments that failed here, all in one basket, as old and as long due as it is said. */
    $this->many = function (int $count, string $age, string $due): array {
        $like = DB::table('payments')->where('id', Bank::payment(['status' => 'failed'])->id)->first();
        $rows = array_map(fn (int $i): array => [...(array) $like, 'id' => (string) Str::uuid7(), 'tran_id' => TranId::next('P'),
            'created_at' => $this->clock->now()->sub($age)->format('Y-m-d H:i:sP'), 'next_check_at' => $this->clock->now()->sub($due)->format('Y-m-d H:i:sP')], range(1, $count));
        foreach (array_chunk($rows, 250) as $chunk) {
            DB::table('payments')->insert($chunk);
        }

        return array_column($rows, 'id');
    };
    /** One run while the workers empty the queue in every pause. [who was handed out, the most that waited at once] */
    $this->runWithFastBank = function (): array {
        $given = [];
        $most = 0;
        $empty = function () use (&$given, &$most): void {
            $waiting = Queue::pushed(CheckPaymentJob::class);
            $most = max($most, $waiting->count());
            array_push($given, ...$waiting->map(static fn (CheckPaymentJob $job): string => $job->paymentId)->all());
            Queue::fake();
        };
        Queue::fake();
        Sleep::fake();
        Sleep::whenFakingSleep(function (CarbonInterval $pause) use ($empty): void {
            $this->clock->advance($pause);
            $empty();
        });
        app()->forgetScopedInstances();
        app()->call([new AskOpenPaymentsJob, 'handle']);
        $empty();
        Sleep::fake();

        return [$given, $most];
    };
    /** A worker takes the job: from now on another one may wait. */
    $this->taken = fn () => (new UniqueLock(app(Repository::class)))->release(new CheckPaymentJob($this->payment->id));
    /** Minutes since the start at which the bank is asked, for this many days, when it says the same every time. */
    $this->times = function (int $days): array {
        $times = [];
        while (($next = $this->payment->refresh()->next_check_at) !== null && $next->lessThan($this->begin->addDays($days))) {
            $this->clock->set($next);
            $times[] = (int) $this->begin->diffInMinutes($next);
            ($this->check)();
        }

        return $times;
    };
});

it('asks after 2, 5, 15 and 60 minutes, every hour for a day, once a night for 7 days, and then no more', function (): void {
    $times = ($this->times)(60);
    $first = $times[27];
    // It is noon in Dhaka: the first night after the day of hours is 39 to 42 hours away, between three and six.
    expect(array_slice($times, 0, 27))->toBe([2, 5, 15, ...array_map(fn (int $hour): int => $hour * 60, range(1, 24))])
        ->and($first)->toBeGreaterThanOrEqual(39 * 60)->toBeLessThan(42 * 60)
        ->and(array_slice($times, 27))->toBe(array_map(fn (int $night): int => $first + 1440 * $night, range(0, 6)))
        ->and($this->payment->next_check_at)->toBeNull()->and($this->payment->checks)->toBe(count($times));
});

it('follows the setting: another plan, other times', function (): void {
    Pay::set('payments.check_plan', ['minutes' => [3, 30], 'hourly_hours' => 2, 'nightly_days' => 1]);
    $times = ($this->times)(60);
    expect(array_slice($times, 0, 5))->toBe([2, 3, 30, 60, 120])->and($times)->toHaveCount(6)->and(intdiv($times[5], 180))->toBe(5);
});

it('goes on after the last night while the bank has not answered, a month at most, and says so at the end', function (): void {
    $this->bank->silent = ['ask'];
    Log::spy();
    $times = ($this->times)(60);
    expect(intdiv((int) end($times), 1440))->toBe(29)->and($this->payment->next_check_at)->toBeNull();
    Log::shouldHaveReceived('error')->once();
});

it('stops when the bank answers after a silence', function (): void {
    $this->bank->silent = ['ask'];
    ($this->times)(12);
    $this->bank->silent = [];
    expect(($this->times)(60))->toHaveCount(1)->and($this->payment->next_check_at)->toBeNull();
});

it('counts from the start of the payment, so a question from a notice or a page moves nothing', function (): void {
    $this->clock->advance('3 minutes');
    foreach (range(1, 4) as $ignored) {
        expect(($this->check)()->next_check_at->equalTo($this->begin->addMinutes(5)))->toBeTrue();
    }
    expect($this->payment->checks)->toBe(4);
});

it('asks on about a payment that failed, was cancelled or ran out here', function (string $status): void {
    $this->payment->forceFill(['status' => $status, 'page_address_enc' => null])->save();
    $this->clock->advance('2 minutes');
    expect(($this->ask)())->toBe([$this->payment->id])->and(($this->check)()->next_check_at->equalTo($this->begin->addMinutes(5)))->toBeTrue();
})->with(['initiated', 'pending', 'failed', 'cancelled', 'expired']);

it('never asks by itself about one that has its answer', function (string $status, array $but): void {
    // As no code of ours leaves it: the time is still there.
    $payment = Payment::factory()->create(['status' => $status, 'next_check_at' => $this->begin->subMinute(), ...$but]);
    $this->clock->advance('1 minute');
    expect(($this->ask)())->toBe([])->and($payment->refresh()->next_check_at)->not->toBeNull();
})->with([['paid', ['paid_at' => '2027-01-15 05:00:00']], ['on_hold', ['hold_reason' => 'risk', 'confirmed_paisa' => 50000]], ['closed', ['hold_reason' => 'amount', 'confirmed_paisa' => 50]]]);

it('hears of a second money after the first was settled, and the plan of a paid payment stays ended', function (): void {
    $tranId = $this->payment->tran_id;
    $this->bank->tries[$tranId] = [Bank::paid($tranId, ['bank_tran_id' => 'B1', 'val_id' => 'V1'])];
    expect(($this->check)()->status)->toBe('paid')->and($this->payment->next_check_at)->toBeNull();
    $checks = $this->payment->checks;
    // A notice makes us ask once more.
    $this->bank->tries[$tranId][] = Bank::paid($tranId, ['bank_tran_id' => 'B2', 'val_id' => 'V2', 'tran_date' => '2027-01-15 12:20:00']);
    expect(($this->check)()->next_check_at)->toBeNull()->and($this->payment->checks)->toBe($checks)
        ->and(Payment::query()->where('gateway_bank_tran_id', 'B2')->sole()->unused_reason)->toBe('paid_twice');
});

it('gives out what is due, oldest first, each once, and only so many that a slow bank keeps up', function (): void {
    DB::table('payments')->where('id', $this->payment->id)->update(['next_check_at' => null]);
    $ids = [];
    foreach (range(1, 45) as $i) {
        $ids[] = Bank::payment(['next_check_at' => $this->begin->subMinutes(100 - $i)])->id;
    }
    Bank::payment(['next_check_at' => $this->begin->addMinute()]);

    expect(($this->ask)())->toBe(array_slice($ids, 0, 40))->and(($this->ask)())->toBe(array_slice($ids, 40))->and(($this->ask)())->toBe([]);
});

it('spreads the night over three hours, so that not every open payment falls due at once', function (): void {
    $minutes = array_map(function (string $id): string {
        app(CheckPlan::class)->next($id, true);

        return Payment::query()->findOrFail($id)->next_check_at->setTimezone('Asia/Dhaka')->format('H:i');
    }, ($this->many)(40, '2 days', '1 minute'));
    expect(count(array_unique($minutes)))->toBeGreaterThan(20)->and(min($minutes) >= '03:00')->toBeTrue()->and(max($minutes) < '06:00')->toBeTrue();
});

it('hands out a thousand in one run while the workers get through, and never lets more than forty wait', function (): void {
    DB::table('payments')->where('id', $this->payment->id)->update(['next_check_at' => null]);
    $ids = ($this->many)(1000, '3 days', '1 minute');
    $begin = $this->clock->now();
    [$given, $most] = ($this->runWithFastBank)();
    sort($given);
    sort($ids);
    expect($given)->toBe($ids)->and($most)->toBe(40)->and($begin->diffInSeconds($this->clock->now()))->toBeLessThan(50);
});

it('ends in time when there is more than one run can hand out', function (): void {
    ($this->many)(1000, '3 days', '1 minute');
    $begin = $this->clock->now();
    Queue::fake();
    Sleep::whenFakingSleep(function () use ($begin): void {
        // Each look takes five seconds here: a slow database.
        $this->clock->advance('5 seconds');
        Queue::fake();
    });
    app()->call([new AskOpenPaymentsJob, 'handle']);
    expect($begin->diffInSeconds($this->clock->now()))->toBeLessThanOrEqual(50);
});

it('stops soon when the bank is slow: forty wait, and no more are taken', function (): void {
    ($this->many)(100, '3 days', '1 minute');
    expect(($this->ask)())->toHaveCount(40)->and(Payment::query()->where('next_check_at', '<=', $this->clock->now())->count())->toBe(60);
    Sleep::assertSleptTimes(21);
});

it('asks about a payment in its first hours before all of the night', function (): void {
    ($this->many)(500, '3 days', '2 hours');
    $this->clock->advance('2 minutes');
    $given = ($this->ask)();
    expect($given[0])->toBe($this->payment->id)->and($given)->toHaveCount(40);
});

it('says once an hour that questions are late', function (): void {
    $lines = [];
    Event::listen(MessageLogged::class, function (MessageLogged $line) use (&$lines): void {
        $lines[] = [$line->level, $line->message, $line->context];
    });
    $this->clock->set($this->payment->next_check_at->addMinutes(15));
    ($this->ask)();
    expect($lines)->toBe([]);

    ($this->many)(3, '3 days', '16 minutes');
    ($this->ask)();
    ($this->many)(2, '3 days', '16 minutes');
    ($this->ask)();
    expect($lines)->toBe([['error', 'payments.questions_are_late', ['count' => 3]]]);
    $this->clock->advance('61 minutes');
    ($this->many)(2, '3 days', '16 minutes');
    ($this->ask)();
    expect($lines)->toHaveCount(2);
});

it('ends at once when nothing is due, also while the queue is full', function (): void {
    expect(($this->ask)())->toBe([]);
    foreach (range(1, 40) as $i) {
        CheckPaymentJob::dispatch("waiting {$i}");
    }
    app()->call([new AskOpenPaymentsJob, 'handle']);
    Sleep::assertNeverSlept();
});

it('is in the queue or at work once, also when the scheduler gives it out again, and a dead worker stops it for two minutes at most', function (): void {
    $schedule = array_values(array_filter(app(Schedule::class)->events(), static fn ($event): bool => $event->description === AskOpenPaymentsJob::class));
    expect($schedule)->toHaveCount(1)->and($schedule[0]->expression)->toBe('* * * * *');
    $waiting = fn (): int => Queue::pushed(AskOpenPaymentsJob::class)->count();
    foreach (range(1, 3) as $ignored) {
        $schedule[0]->run(app());
    }
    expect($waiting())->toBe(1);
    // Its worker died and never gave the lock back.
    $this->clock->advance('121 seconds');
    $schedule[0]->run(app());
    expect($waiting())->toBe(2)
        // Not only until a worker takes it, but until it is done; longer than it may run. And no worker of the payments is lost to it.
        ->and(new AskOpenPaymentsJob)->toBeInstanceOf(ShouldBeUnique::class)->not->toBeInstanceOf(ShouldBeUniqueUntilProcessing::class)
        ->and((new AskOpenPaymentsJob)->uniqueFor)->toBeGreaterThan((new AskOpenPaymentsJob)->timeout)->and((new AskOpenPaymentsJob)->queue)->toBeNull();
});

it('gives out nothing while the queue is full', function (): void {
    $this->clock->advance('2 minutes');
    foreach (range(1, 40) as $i) {
        CheckPaymentJob::dispatch("waiting {$i}");
    }
    app()->call([new AskOpenPaymentsJob, 'handle']);
    expect(Queue::pushed(CheckPaymentJob::class))->toHaveCount(40)->and($this->payment->refresh()->next_check_at->equalTo($this->begin->addMinutes(2)))->toBeTrue();
});

it('asks again soon when a job was lost or a worker died: before the question, or between the answer and the write', function (string $where): void {
    $this->bank->tries[$this->payment->tran_id] = [Bank::paid($this->payment->tran_id)];
    // The last night of the plan: nothing comes after it by itself.
    $last = $this->begin->addDays(8);
    DB::table('payments')->where('id', $this->payment->id)->update(['created_at' => $this->begin->subDays(20), 'next_check_at' => $last]);
    $this->clock->set($last);
    expect(($this->ask)())->toContain($this->payment->id);
    if ($where !== 'the job was lost') {
        // What a worker leaves that dies while the bank is asked; the test below shows that this stands before the question.
        if ($where === 'before the question') {
            app(CheckPlan::class)->begin($this->payment->id);
        }
        if ($where === 'before the write') {
            DB::statement("CREATE FUNCTION pg_temp.killed() RETURNS trigger LANGUAGE plpgsql AS 'BEGIN RAISE EXCEPTION ''killed''; END'");
            DB::statement("CREATE TRIGGER killed BEFORE UPDATE OF status ON payments FOR EACH ROW WHEN (NEW.status = 'paid') EXECUTE FUNCTION pg_temp.killed()");
        }
        if ($where === 'before the write') {
            expect(fn () => ($this->check)())->toThrow(QueryException::class);
        }
        expect($this->payment->refresh()->status)->toBe('pending');
    }
    if ($where === 'before the write') {
        DB::statement('DROP TRIGGER killed ON payments');
    }
    $this->clock->advance('15 minutes');
    expect(($this->ask)())->toContain($this->payment->id)->and(($this->check)()->status)->toBe('paid');
})->with(['the job was lost', 'before the question', 'before the write']);

it('has set the time of the next question before it asks, and holds nothing else', function (): void {
    $seen = null;
    $this->bank->meanwhile = function () use (&$seen): void {
        $seen = [$this->payment->refresh()->next_check_at->equalTo($this->clock->now()->addMinutes(5)), $this->payment->checks];
    };
    $this->clock->advance('2 minutes');
    ($this->check)();
    expect($seen)->toBe([true, 1])->and($this->payment->refresh()->next_check_at->equalTo($this->begin->addMinutes(5)))->toBeTrue();
});

it('takes the first of three questions of a page at once and the last one ten seconds later, never more', function (): void {
    CheckPaymentJob::soon($this->payment->id);
    expect(Queue::pushed(CheckPaymentJob::class))->toHaveCount(1)->and(Queue::pushed(CheckPaymentJob::class)[0]->delay)->toBeNull();
    ($this->taken)();
    CheckPaymentJob::soon($this->payment->id);
    CheckPaymentJob::soon($this->payment->id);
    expect(Queue::pushed(CheckPaymentJob::class))->toHaveCount(2)->and(Queue::pushed(CheckPaymentJob::class)[1]->delay)->toBe(10);
    ($this->taken)();
    $this->clock->advance('11 seconds');
    CheckPaymentJob::soon($this->payment->id);
    expect(Queue::pushed(CheckPaymentJob::class))->toHaveCount(3)->and(Queue::pushed(CheckPaymentJob::class)[2]->delay)->toBeNull();
});

it('counts no further than the column can', function (): void {
    DB::table('payments')->where('id', $this->payment->id)->update(['checks' => 32767]);
    expect(($this->check)()->checks)->toBe(32767);
});

it('writes the news of the bank into the diary once, sealed, and a silence not at all', function (): void {
    $tranId = $this->payment->tran_id;
    ($this->check)();
    $this->bank->silent = ['ask'];
    ($this->check)();
    expect(PaymentEvent::query()->count())->toBe(0);
    $this->bank->silent = [];
    $this->bank->tries[$tranId] = [Bank::notPaid($tranId)];
    foreach (range(1, 3) as $ignored) {
        ($this->check)();
    }
    $row = PaymentEvent::query()->sole();
    expect([$row->source, $row->signature_ok, array_keys($row->payload)])->toBe(['status_query', null, ['sealed']])
        ->and(app(PaymentDiary::class)->read($row))->toBe(['tries' => [['state' => 'failed', 'number' => '2701151202001NoPe0000000000', 'validation' => null, 'paisa' => 0, 'currency' => 'BDT', 'risky' => false, 'brand' => null, 'at' => '2027-01-15T06:02:00Z']]]);
    $this->bank->tries[$tranId][] = Bank::notPaid($tranId, 'CANCELLED', ['tran_date' => '2027-01-15 12:04:00']);
    ($this->check)();
    expect(PaymentEvent::query()->count())->toBe(2);
});

it('says which currency came: the payment itself only holds taka', function (): void {
    $this->bank->tries[$this->payment->tran_id] = [Bank::paid($this->payment->tran_id, ['currency_type' => 'USD', 'currency_amount' => '5.00'])];
    ($this->check)();
    expect(app(PaymentDiary::class)->read(PaymentEvent::query()->sole())['tries'][0]['currency'])->toBe('USD');
});

describe('when the bank stays silent', function (): void {
    beforeEach(function (): void {
        $this->bank->silent = ['ask'];
        $this->told = fn (): int => Notification::query()->where('user_id', $this->user->id)->where('template_key', MoneyNotices::CHECKING)->count();
    });

    it('tells the payer once that we are checking, after the minutes of the setting', function (): void {
        $this->clock->advance('14 minutes');
        ($this->check)();
        expect(($this->told)())->toBe(0);
        $this->clock->advance('1 minute');
        ($this->check)();
        ($this->check)();
        expect(($this->told)())->toBe(1);
    });

    it('waits as long as the setting says', function (): void {
        Pay::set('payments.unknown_after_minutes', 40);
        $this->clock->advance('39 minutes');
        ($this->check)();
        expect(($this->told)())->toBe(0);
        $this->clock->advance('1 minute');
        ($this->check)();
        expect(($this->told)())->toBe(1);
    });

    it('says nothing when the consult was paid with another try', function (): void {
        $this->bank->silent = [];
        $second = Bank::paid($this->payment->tran_id);
        $this->bank->tries[$this->payment->tran_id] = [Bank::notPaid($this->payment->tran_id)];
        ($this->check)();
        $again = Payment::query()->findOrFail(Pay::start($this->user, $this->bookingId)->paymentId);
        $this->bank->tries[$again->tran_id] = [[...$second, 'tran_id' => $again->tran_id]];
        ($this->check)($again->id);
        $this->bank->silent = ['ask'];
        $this->clock->advance('20 minutes');
        ($this->check)();
        expect($again->refresh()->status)->toBe('paid')->and(($this->told)())->toBe(0);
    });
});

it('SecondGateway: a payment is asked where it was begun, also after the switch to another company', function (): void {
    config(['payments.gateway' => 'practice']);
    $oldId = (string) Pay::start($this->user, ($this->book)('2027-01-18 09:00'))->paymentId;
    Pay::press($oldId, PracticeButton::Paid);
    config(['payments.gateway' => 'sslcommerz']);
    $newId = $this->payment->id;
    $tranId = $this->payment->tran_id;
    // The same number of the bank at both companies: two moneys, not one.
    $number = app(PracticeGateway::class)->ask(Payment::query()->findOrFail($oldId)->tran_id)[0]->bankTranId;
    $this->bank->tries[$tranId] = [Bank::paid($tranId, ['bank_tran_id' => $number])];
    ($this->check)($oldId);
    expect($this->bank->kinds())->toBe([]);
    ($this->check)($newId);

    expect(Payment::query()->whereKey([$oldId, $newId])->orderBy('gateway')->get()->map(fn (Payment $one): array => [$one->gateway, $one->status, $one->gateway_bank_tran_id])->all())
        ->toBe([['practice', 'paid', $number], ['sslcommerz', 'paid', $number]])->and(Pay::balances()[1100])->toBe(1000);
});

it('holds no row while it asks, on any way to the bank', function (): void {
    $depth = DB::transactionLevel();
    ($this->check)((string) Pay::start($this->user, ($this->book)('2027-01-18 09:00'))->paymentId);
    expect($this->bank->kinds())->toBe(['page', 'ask'])->and(array_unique(array_column($this->bank->calls, 'depth')))->toBe([$depth]);
});

it('uses an index for what it asks the database', function (): void {
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = [$query->sql, $query->bindings];
    });
    $this->clock->advance('2 minutes');
    ($this->ask)();
    $due = array_values(array_filter($queries, fn (array $one): bool => str_starts_with($one[0], 'select') && str_contains($one[0], 'next_check_at')));
    // What is late, the early ones, the others.
    expect($due)->toHaveCount(3);
    foreach ($due as $query) {
        expect(IndexPlan::of(...$query))->toContain('payments_next_check_at_index');
    }

    $queries = [];
    app(PaymentDiary::class)->validationId($this->payment);
    expect($queries)->toHaveCount(1)->and(IndexPlan::of(...$queries[0]))->toContain('payment_events_payment_index');
});
