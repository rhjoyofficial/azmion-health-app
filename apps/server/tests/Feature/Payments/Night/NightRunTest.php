<?php

declare(strict_types=1);

use App\Core\Queues\QueueName;
use App\Modules\Payments\Gateway\PaymentDiary;
use App\Modules\Payments\Jobs\NightlyCompareJob;
use App\Modules\Payments\Jobs\SweepMoneyJob;
use App\Modules\Payments\Models\MoneyDifference;
use App\Modules\Payments\Models\NightRun;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Support\NightRows;
use App\Modules\Payments\Support\TranId;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\IndexPlan;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\SmallAccount;
use Tests\Support\SslCommerzFake as Bank;

/*
 * How the night walks (plan-WP-13 decision 42): small batches, one question after the other, the place kept with each answer, so that a
 * night that was stopped goes on where it stood. Two halves, each with a place of its own: first `paid` (paid and not compared yet, and
 * what does not agree with the bank), then `payments` (the unpaid of seven days). What it finds is NightCompareTest.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    // The night looks for rows by the time in their id, so ids follow the clock of the test.
    Str::createUuidsUsing(fn () => Uuid::uuid7($this->clock->now()));
    $this->bank = Bank::boot();
    Queue::fake();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->bookingId = Pay::booked($this->user, $this->person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00'))->id;
    $this->payment = Payment::query()->findOrFail(Pay::start($this->user, $this->bookingId)->paymentId);
    $this->bank->calls = [];
    /** So many more attempts of the same basket that failed. Their numbers, in the order of their ids. */
    $this->failed = function (int $count): array {
        $like = (array) DB::table('payments')->where('id', $this->payment->id)->first();
        $rows = array_map(fn (int $i): array => [...$like, 'id' => (string) Str::uuid7(), 'tran_id' => TranId::next('P'), 'status' => 'failed', 'page_address_enc' => null], range(1, $count));
        DB::table('payments')->insert($rows);

        return array_column($rows, 'tran_id');
    };
    /** So many that are paid here and, with the same number, at the bank. Each is money that came too late, so no basket is asked. */
    $this->paid = function (int $count, ?CarbonImmutable $at = null): array {
        $at ??= $this->clock->now();
        $like = (array) DB::table('payments')->where('id', $this->payment->id)->first();
        $rows = array_map(static fn (int $i): array => [...$like, 'id' => (string) Uuid::uuid7($at), 'tran_id' => $tranId = TranId::next('P'), 'status' => 'paid', 'late_after_hold' => true,
            'unused_reason' => 'paid_twice', 'paid_at' => $at, 'confirmed_paisa' => 50000, 'gateway_bank_tran_id' => "B{$tranId}", 'page_address_enc' => null, 'next_check_at' => null,
            'created_at' => $at, 'updated_at' => $at], range(1, $count));
        DB::table('payments')->insert($rows);
        foreach ($rows as $row) {
            $this->bank->tries[$row['tran_id']] = [Bank::paid($row['tran_id'], ['bank_tran_id' => $row['gateway_bank_tran_id']])];
        }

        return array_column($rows, 'tran_id');
    };
    $this->run = function (object $job): float {
        app()->forgetScopedInstances();
        $begin = $this->clock->now();
        app()->call([$job, 'handle']);

        return $begin->diffInSeconds($this->clock->now());
    };
    /** Everything that waits in the queue, and what that sends. For each batch: its seconds, its questions. */
    $this->follow = function (): array {
        $batches = [];
        while (($next = Queue::pushed(NightlyCompareJob::class)->first()) !== null && count($batches) < 300) {
            Queue::fake();
            $before = count($this->bank->calls);
            $seconds = ($this->run)($next);
            $batches[] = [$seconds, count($this->bank->calls) - $before];
        }

        return $batches;
    };
    /** The night of this date from half past one, as far as it comes by itself. */
    $this->night = function (string $date = '2027-01-16'): array {
        $this->clock->set(CarbonImmutable::parse("{$date} 01:30", 'Asia/Dhaka'));
        Queue::fake();
        NightlyCompareJob::dispatch();

        return ($this->follow)();
    };
    /** Ten minutes and a bit later the sweep looks whether something stands still. */
    $this->later = function (string $wait = '11 minutes'): array {
        $this->clock->advance($wait);
        Queue::fake();
        ($this->run)(new SweepMoneyJob);

        return ($this->follow)();
    };
    /** These numbers of ours the bank never answers about. */
    $this->mute = function (array $tranIds): void {
        $this->bank->meanwhile = function () use ($tranIds): void {
            $this->bank->silent = in_array($this->bank->calls[array_key_last($this->bank->calls)]['fields']['tran_id'], $tranIds, true) ? ['ask'] : [];
        };
    };
    $this->asked = fn (): array => array_map(static fn (array $call): string => $call['fields']['tran_id'], $this->bank->calls);
    $this->row = fn (string $part = 'payments', string $night = '2027-01-16'): NightRun => NightRun::query()->where('part', $part)->where('night', $night)->sole();
    /** Of one half: asked, not asked, done. */
    $this->stand = fn (string $part = 'payments', string $night = '2027-01-16'): array => [($this->row)($part, $night)->asked, ($this->row)($part, $night)->not_asked, ($this->row)($part, $night)->finished_at !== null];
});

afterEach(fn () => Str::createUuidsNormally());

it('asks about 250 payments in three batches, one after the other, each once', function (): void {
    $numbers = [$this->payment->tran_id, ...($this->failed)(249)];
    $batches = array_values(array_filter(array_column(($this->night)(), 1)));
    expect($batches)->toBe([100, 100, 50])->and(($this->asked)())->toBe($numbers)->and(($this->stand)())->toBe([250, 0, true])
        ->and(($this->row)()->last_id)->toBe(Payment::query()->orderByDesc('id')->value('id'))->and(($this->stand)('paid'))->toBe([0, 0, true]);
});

it('asks about the paid ones first, and about each of them until the bank has answered once', function (): void {
    $failed = ($this->failed)(3);
    $paid = ($this->paid)(150);
    ($this->night)();
    expect(($this->asked)())->toBe([...$paid, $this->payment->tran_id, ...$failed])->and(($this->stand)('paid'))->toBe([150, 0, true]);
    $this->bank->calls = [];
    ($this->night)('2027-01-17');
    expect(($this->asked)())->toBe([$this->payment->tran_id, ...$failed])->and(($this->stand)('paid', '2027-01-17'))->toBe([0, 0, true]);
});

it('writes its place with each answer', function (): void {
    ($this->failed)(4);
    $places = [];
    $this->bank->meanwhile = function () use (&$places): void {
        $places[] = [($this->row)()->last_id, ($this->row)()->asked];
    };
    ($this->night)();
    $ids = Payment::query()->orderBy('id')->pluck('id')->all();
    expect($places)->toBe([[null, 0], [$ids[0], 1], [$ids[1], 2], [$ids[2], 3], [$ids[3], 4]]);
});

it('goes on behind the last answer after a worker died, and asks nobody twice but the one that was open', function (): void {
    ($this->failed)(149);
    $ids = Payment::query()->orderBy('id')->pluck('id')->all();
    SmallAccount::aside(fn () => DB::unprepared("CREATE FUNCTION pg_temp.killed() RETURNS trigger LANGUAGE plpgsql AS 'BEGIN RAISE EXCEPTION ''killed''; END';
        CREATE TRIGGER killed BEFORE UPDATE ON night_runs FOR EACH ROW WHEN (NEW.last_id = '{$ids[120]}') EXECUTE FUNCTION pg_temp.killed()"));
    expect(fn () => ($this->night)())->toThrow(QueryException::class)->and(($this->row)()->asked)->toBe(120);
    SmallAccount::aside(fn () => DB::statement('DROP TRIGGER killed ON night_runs'));

    expect(($this->later)('9 minutes'))->toBe([]);
    ($this->later)('1 minute');
    $times = array_count_values(($this->asked)());
    expect(array_filter($times, static fn (int $count): bool => $count > 1))->toBe([Payment::query()->findOrFail($ids[120])->tran_id => 2])
        ->and($times)->toHaveCount(150)->and(($this->stand)())->toBe([150, 0, true]);
});

it('keeps each job under a minute with a bank that takes 15 seconds a question', function (): void {
    ($this->failed)(9);
    $this->bank->meanwhile = fn () => $this->clock->advance('15 seconds');
    $batches = ($this->night)();
    expect(max(array_column($batches, 0)))->toBeLessThanOrEqual(55)->and(($this->stand)())->toBe([10, 0, true])->and(array_count_values(($this->asked)()))->toHaveCount(10);
});

it('asks by our number only, also when a notice named a validation: that would be two questions', function (): void {
    $this->bank->tries[$this->payment->tran_id] = [Bank::paid($this->payment->tran_id)];
    $this->call('POST', '/webhooks/sslcommerz/ipn', server: ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], content: http_build_query(Bank::notice($this->payment->tran_id)))->assertOk();
    expect(app(PaymentDiary::class)->validationId($this->payment))->not->toBeNull();
    ($this->night)();
    expect($this->bank->kinds())->toBe(['ask']);
});

describe('when the bank is silent', function (): void {
    it('stops after three questions without an answer, keeps its place, and goes on later as if nothing had been', function (): void {
        $numbers = [$this->payment->tran_id, ...($this->failed)(9)];
        ($this->mute)(array_slice($numbers, 4));
        ($this->night)();
        expect($this->bank->calls)->toHaveCount(7)->and(($this->stand)())->toBe([4, 0, false]);

        $this->bank->meanwhile = null;
        $this->bank->silent = [];
        ($this->later)();
        expect(($this->stand)())->toBe([10, 0, true])->and(array_slice(($this->asked)(), 7))->toBe(array_slice($numbers, 4));
    });

    it('passes over the rows that stop it a second time, says how many, and asks the ones behind them', function (): void {
        $numbers = [$this->payment->tran_id, ...($this->failed)(9)];
        ($this->mute)(array_slice($numbers, 4, 3));
        ($this->night)();
        expect(($this->stand)())->toBe([4, 0, false]);
        ($this->later)();
        expect(($this->stand)())->toBe([7, 3, true])->and(array_slice(($this->asked)(), -3))->toBe(array_slice($numbers, 7));
    });

    it('passes over one answer that cannot be read when the next one is good, and counts it as not asked', function (): void {
        $numbers = [$this->payment->tran_id, ...($this->failed)(9)];
        ($this->mute)([$numbers[2]]);
        ($this->night)();
        expect($this->bank->calls)->toHaveCount(10)->and(($this->stand)())->toBe([9, 1, true]);
    });

    it('never calls a half done whose last rows nobody answered: it tries once more first', function (): void {
        $this->bank->silent = ['ask'];
        ($this->night)();
        expect(($this->stand)())->toBe([0, 0, false])->and(($this->row)()->last_id)->toBeNull()->and(($this->later)('9 minutes'))->toBe([]);
        ($this->later)('2 minutes');
        expect(($this->stand)())->toBe([0, 1, true])->and($this->bank->calls)->toHaveCount(2);
    });

    it('comes to its end with a bank that is silent for hours, a few rows at a time', function (): void {
        ($this->failed)(6);
        $this->bank->silent = ['ask'];
        $this->bank->meanwhile = fn () => $this->clock->advance('16 seconds');
        $seconds = array_column(($this->night)(), 0);
        for ($i = 0; $i < 10 && ! ($this->stand)()[2]; $i++) {
            array_push($seconds, ...array_column(($this->later)(), 0));
        }
        expect(($this->stand)())->toBe([0, 7, true])->and(max($seconds))->toBeLessThanOrEqual(55);
    });
});

describe('the paid ones', function (): void {
    it('are all asked after three nights without power', function (): void {
        $day = CarbonImmutable::parse('2027-01-12 14:00', 'Asia/Dhaka')->utc();
        $paid = [];
        foreach (range(0, 3) as $i) {
            array_push($paid, ...($this->paid)(2, $day->addDays($i)));
        }
        ($this->night)();
        expect(array_slice(($this->asked)(), 0, 8))->toBe($paid)->and(Payment::query()->where('status', 'paid')->whereNull('compared_at')->count())->toBe(0);
    });

    it('come the night after when the limit is smaller than a day, before all unpaid ones, and nobody waits for ever', function (): void {
        $lines = [];
        Event::listen(MessageLogged::class, function (MessageLogged $line) use (&$lines): void {
            $lines[] = [$line->level, $line->message, $line->context];
        });
        Pay::set('payments.nightly_check_limit', 100);
        $paid = ($this->paid)(230);
        ($this->night)();
        expect(($this->asked)())->toBe(array_slice($paid, 0, 100))->and(($this->stand)('paid'))->toBe([100, 130, true])->and(($this->stand)())->toBe([0, 1, true])
            ->and($lines)->toContain(['error', 'payments.night_limit_reached', ['part' => 'paid', 'not_asked' => 130]])
            ->toContain(['error', 'payments.night_limit_reached', ['part' => 'payments', 'not_asked' => 1]]);
        ($this->night)('2027-01-17');
        ($this->night)('2027-01-18');
        expect(($this->asked)())->toBe([...$paid, $this->payment->tran_id])->and(($this->stand)('paid', '2027-01-18'))->toBe([30, 0, true])->and(($this->stand)('payments', '2027-01-18'))->toBe([1, 0, true]);
    });

    it('go on the list when the bank says nothing about one for seven days, beside a hundred good ones, and it is asked on', function (): void {
        $paid = ($this->paid)(101);
        ($this->mute)([$paid[50]]);
        $bad = Payment::query()->where('tran_id', $paid[50])->sole();
        ($this->night)();
        expect(($this->stand)('paid'))->toBe([100, 1, true]);
        foreach (range(17, 22) as $day) {
            ($this->night)("2027-01-{$day}");
            ($this->later)();
            expect(($this->stand)('paid', "2027-01-{$day}"))->toBe([0, 1, true]);
        }
        expect(MoneyDifference::query()->count())->toBe(0)->and(array_count_values(($this->asked)())[$paid[49]])->toBe(1);

        ($this->night)('2027-01-23');
        ($this->later)();
        ($this->night)('2027-01-24');
        ($this->later)();
        $row = MoneyDifference::query()->sole();
        expect([$row->kind, $row->payment_id, $row->expected_paisa, $row->found_paisa, $row->status])->toBe(['ours_only', $bad->id, 50000, 0, 'open']);

        // It is asked on, once a night, and an answer ends it.
        $this->bank->meanwhile = null;
        $this->bank->silent = [];
        $this->bank->calls = [];
        ($this->night)('2027-01-25');
        ($this->night)('2027-01-26');
        expect(array_count_values(($this->asked)())[$paid[50]])->toBe(1)->and($row->refresh()->status)->toBe('gone')->and($bad->refresh()->compared_at)->not->toBeNull();
    });

    it('get the mark without a new time of change and without an event', function (): void {
        $tranId = ($this->paid)(1)[0];
        $before = Payment::query()->where('tran_id', $tranId)->sole();
        $heard = 0;
        foreach (['updating', 'updated', 'saved'] as $event) {
            Event::listen("eloquent.{$event}: ".Payment::class, function () use (&$heard): void {
                $heard++;
            });
        }
        ($this->night)();
        $after = $before->fresh();
        expect($after?->compared_at?->equalTo($this->clock->now()))->toBeTrue()->and($after?->updated_at->equalTo($before->updated_at))->toBeTrue()->and($heard)->toBe(0);
    });
});

it('starts once a night, also when it is started twice', function (): void {
    ($this->failed)(3);
    ($this->night)();
    ($this->night)();
    expect(($this->asked)())->toHaveCount(4)->and(NightRun::query()->pluck('part')->sort()->values()->all())->toBe(['paid', 'payments', 'refunds']);
});

it('ends quietly when another batch has taken the night meanwhile, and writes nothing about its last answer', function (): void {
    $lines = [];
    Event::listen(MessageLogged::class, function (MessageLogged $line) use (&$lines): void {
        $lines[] = [$line->level, $line->message, $line->context];
    });
    ($this->paid)(5);
    $n = 0;
    $this->bank->meanwhile = function () use (&$n): void {
        if (++$n === 2) {
            DB::table('night_runs')->where('part', 'paid')->update(['busy_until' => '2027-01-15 19:35:00+00']);
        }
    };
    expect(($this->night)())->toHaveCount(1)->and($n)->toBe(2)->and(($this->stand)('paid'))->toBe([1, 0, false])
        ->and(Payment::query()->whereNotNull('compared_at')->count())->toBe(1)->and(MoneyDifference::query()->count())->toBe(0)
        ->and(($this->row)('paid')->busy_until?->equalTo('2027-01-15 19:35:00'))->toBeTrue()->and($lines)->toBe([['info', 'payments.night_is_taken', ['part' => 'paid']]]);
});

it('does not begin beside a batch that is at work, and does after a dead one', function (): void {
    ($this->failed)(2);
    $inside = null;
    $this->bank->meanwhile = function () use (&$inside): void {
        if ($inside === null) {
            $before = count($this->bank->calls);
            $inside = false;
            ($this->run)(new NightlyCompareJob);
            $inside = count($this->bank->calls) - $before;
        }
    };
    ($this->night)();
    expect($inside)->toBe(0)->and(($this->stand)())->toBe([3, 0, true]);
});

it('is free again after each batch, so the next one need not wait', function (): void {
    ($this->failed)(150);
    ($this->night)();
    expect(NightRun::query()->whereNotNull('busy_until')->count())->toBe(0)->and(($this->stand)())->toBe([151, 0, true]);
});

it('goes on with a night that stands still for a week, before the new one, and no longer', function (): void {
    $this->bank->silent = ['ask'];
    ($this->night)();
    $this->bank->silent = [];
    ($this->night)('2027-01-22');
    expect(($this->stand)())->toBe([1, 0, true])->and(($this->stand)('payments', '2027-01-22'))->toBe([1, 0, true]);

    DB::table('night_runs')->where('part', 'payments')->update(['finished_at' => null]);
    ($this->night)('2027-01-24');
    ($this->later)();
    expect(($this->row)()->finished_at)->toBeNull()->and(($this->row)('payments', '2027-01-22')->finished_at)->not->toBeNull();
});

it('starts later in the day when nobody was there at half past one', function (): void {
    $this->clock->set(CarbonImmutable::parse('2027-01-16 01:35', 'Asia/Dhaka'));
    expect(($this->later)('0 minutes'))->toBe([]);
    ($this->later)('9 hours');
    expect(($this->stand)())->toBe([1, 0, true])->and(($this->later)())->toBe([]);
});

it('can be started for a day of before, after a backup was put back', function (): void {
    $this->clock->advance('20 days');
    Queue::fake();
    NightlyCompareJob::dispatch('2027-01-16');
    ($this->follow)();
    expect(($this->asked)())->toBe([$this->payment->tran_id])->and(($this->stand)())->toBe([1, 0, true]);
});

it('goes on while new payments are off', function (): void {
    Pay::set('payments.enabled', false);
    config(['payments.gateway' => 'off']);
    ($this->night)();
    expect(($this->asked)())->toBe([$this->payment->tran_id]);
});

it('holds no row while it asks', function (): void {
    ($this->paid)(2);
    ($this->night)();
    expect(array_unique(array_column($this->bank->calls, 'depth')))->toBe([DB::transactionLevel()])->and($this->bank->calls)->toHaveCount(3);
});

it('starts at half past one in Dhaka, on the queue of the payments, and waits there once', function (): void {
    $events = array_values(array_filter(app(Schedule::class)->events(), static fn ($event): bool => $event->description === NightlyCompareJob::class));
    expect($events)->toHaveCount(1)->and([$events[0]->expression, $events[0]->timezone])->toBe(['30 1 * * *', 'Asia/Dhaka']);
    $job = new NightlyCompareJob;
    expect($job)->toBeInstanceOf(ShouldBeUniqueUntilProcessing::class)->and($job->queue)->toBe(QueueName::Payments->value)->and($job->timeout)->toBeGreaterThan(55)->toBeLessThanOrEqual(60)
        ->and((new NightlyCompareJob('a'))->uniqueId())->not->toBe((new NightlyCompareJob('b'))->uniqueId());
});

describe('whom it asks about', function (): void {
    beforeEach(function (): void {
        $this->clock->set(CarbonImmutable::parse('2027-01-16 01:30', 'Asia/Dhaka'));
        /** A payment as it stands, without a booking behind it: only the list is read here. */
        $this->stands = function (string $opened, array $but = []): string {
            $at = CarbonImmutable::parse($opened, 'Asia/Dhaka')->utc();

            return Bank::payment(['id' => (string) Uuid::uuid7($at), 'created_at' => $at, 'updated_at' => $at, 'status' => 'failed', 'session_key' => 'S', ...$but])->id;
        };
        $this->hasMoney = fn (string $opened, array $but = []): string => ($this->stands)($opened, ['status' => 'paid', 'gateway_bank_tran_id' => Str::random(20),
            'paid_at' => $this->clock->now()->subHour(), ...$but]);
        $this->differs = function (string $paymentId, string $kind, string $status = 'open'): void {
            DB::table('money_differences')->insert(['kind' => $kind, 'payment_id' => $paymentId, 'found_at' => $this->clock->now(), 'last_seen_at' => $this->clock->now(), 'status' => $status]);
        };
        $this->list = function (string $part): array {
            NightRun::query()->delete();
            $run = NightRun::factory()->create(['night' => '2027-01-16', 'part' => $part, 'started_at' => $this->clock->now()]);
            $all = app(NightRows::class)->next($run, 100);
            expect(app(NightRows::class)->count($run))->toBe(count($all));

            return array_values(array_diff($all, [$this->payment->id]));
        };
    });

    it('takes every unpaid one of the last seven days, and no older one', function (): void {
        ($this->stands)('2027-01-08 23:00');
        $ids = [($this->stands)('2027-01-09 01:00'), ($this->stands)('2027-01-12 09:00', ['status' => 'expired']), ($this->stands)('2027-01-15 23:59', ['status' => 'cancelled']),
            ($this->stands)('2027-01-16 01:00', ['status' => 'pending'])];
        expect(($this->list)('payments'))->toBe($ids)->and(($this->list)('paid'))->toBe([]);
    });

    it('takes an unpaid one without a page: the answer to its start may have been lost', function (): void {
        $id = ($this->stands)('2027-01-15 09:00', ['status' => 'initiated', 'session_key' => null]);
        expect(($this->list)('payments'))->toBe([$id]);
    });

    it('leaves out money without a page of its own: the bank does not know its number', function (): void {
        $paid = ($this->hasMoney)('2027-01-15 09:00', ['session_key' => null]);
        $held = ($this->stands)('2027-01-15 09:00', ['status' => 'on_hold', 'hold_reason' => 'amount', 'confirmed_paisa' => 49950, 'gateway_bank_tran_id' => 'A', 'session_key' => null]);
        ($this->differs)($held, 'amount');
        ($this->differs)($paid, 'amount');
        expect(($this->list)('payments'))->toBe([])->and(($this->list)('paid'))->toBe([]);
    });

    it('takes a held one, and never a closed one', function (): void {
        $held = ($this->stands)('2027-01-14 09:00', ['status' => 'on_hold', 'hold_reason' => 'risk', 'confirmed_paisa' => 50000, 'gateway_bank_tran_id' => 'A']);
        ($this->stands)('2027-01-14 10:00', ['status' => 'closed', 'hold_reason' => 'amount', 'confirmed_paisa' => 50, 'gateway_bank_tran_id' => 'B']);
        expect(($this->list)('payments'))->toBe([$held]);
    });

    it('takes what was paid and not compared, however old, also when it went back since', function (): void {
        $ids = [($this->hasMoney)('2026-12-20 09:00'), ($this->hasMoney)('2027-01-15 23:50')];
        DB::table('payments')->where('id', $ids[1])->update(['status' => 'refunded']);
        ($this->hasMoney)('2027-01-15 09:00', ['compared_at' => $this->clock->now()]);
        expect(($this->list)('paid'))->toBe($ids)->and(($this->list)('payments'))->toBe([]);
    });

    it('takes those with an open difference with the bank again, once, whether they were compared or not', function (): void {
        $compared = ($this->hasMoney)('2026-12-20 09:00', ['compared_at' => $this->clock->now()]);
        ($this->differs)($compared, 'ours_only', 'gone');
        ($this->differs)($compared, 'unused_waits');
        expect(($this->list)('paid'))->toBe([]);
        ($this->differs)($compared, 'ours_only');
        $both = ($this->hasMoney)('2026-12-21 09:00');
        ($this->differs)($both, 'amount');
        ($this->differs)($both, 'twice');
        $unpaid = ($this->stands)('2027-01-14 09:00');
        ($this->differs)($unpaid, 'bank_only');
        expect(($this->list)('paid'))->toBe([$compared, $both, $unpaid])->and(($this->list)('payments'))->toBe([]);
    });

    it('reads each half by its index', function (string $part, array $indexes): void {
        ($this->hasMoney)('2027-01-15 09:00');
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = [$query->sql, $query->bindings];
        });
        ($this->list)($part);
        $list = array_values(array_filter($queries, static fn (array $one): bool => str_contains($one[0], 'money_differences')));
        // The rows, and how many there are. For the count of a near empty table any index of the payments is as good.
        expect($list)->toHaveCount(2);
        $plans = array_map(static fn (array $query): string => IndexPlan::of(...$query), $list);
        expect($plans[0])->not->toContain('Seq Scan')->and($plans[1])->not->toContain('Seq Scan');
        foreach ($indexes as $index) {
            expect($plans[0])->toMatch($index);
        }
        // Both unique keys of a payment begin with its id.
    })->with([['paid', ['/payments_not_compared_index/', '/money_differences_open_index/']], ['payments', ['/(payments_pkey|payments_id_checkout_unique) on payments p .*\\n +Index Cond: \\(\\(id > .* AND \\(id < /', '/money_differences_open_index/']]]);
});
