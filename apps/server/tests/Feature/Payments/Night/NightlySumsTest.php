<?php

declare(strict_types=1);

use App\Core\Queues\QueueName;
use App\Modules\Booking\Models\Booking;
use App\Modules\Payments\Jobs\CheckPaymentJob;
use App\Modules\Payments\Jobs\NightlySumsJob;
use App\Modules\Payments\Jobs\SettleBookingDebtsJob;
use App\Modules\Payments\Jobs\SweepMoneyJob;
use App\Modules\Payments\Models\Invoice;
use App\Modules\Payments\Models\MoneyDifference;
use App\Modules\Payments\Models\NightRun;
use App\Modules\Payments\Models\PatientDue;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Support\SumLists;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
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
 * The night holds our own sums against each other (plan-WP-13 decision 42): the balances against their lines, and four accounts against
 * the lists that explain them. One false row, written by plain SQL past every guard, has to stand on the list the next morning (T17).
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    Str::createUuidsUsing(fn () => Uuid::uuid7($this->clock->now()));
    $this->bank = Bank::boot();
    Queue::fake();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = CalendarFixtures::doctor();
    $this->book = fn (string $at) => Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, $at));
    $this->check = function (string $paymentId): Payment {
        ($this->run)(new CheckPaymentJob($paymentId));

        return Payment::query()->findOrFail($paymentId);
    };
    $this->pay = function (string $at, array $but = []): Payment {
        $payment = Payment::query()->findOrFail(Pay::start($this->user, ($this->book)($at)->id)->paymentId);
        $this->bank->tries[$payment->tran_id] = [Bank::paid($payment->tran_id, ['bank_tran_id' => "B{$payment->tran_id}", ...$but])];

        return ($this->check)($payment->id);
    };
    /** Something of everything: a share that waits, money that must go back in all its ways, a due, and a wallet part at the bank. */
    $this->everything = function (): void {
        Pay::set('booking.max_unpaid', 10);
        ($this->pay)('2027-01-18 09:00');
        ($this->pay)('2027-01-18 10:00', ['risk_level' => '1', 'risk_title' => 'Risky']);
        // Two payments under one number: the second one goes back, and its refund row waits.
        $twice = ($this->pay)('2027-01-18 11:00');
        $this->bank->tries[$twice->tran_id][] = Bank::paid($twice->tran_id, ['bank_tran_id' => "C{$twice->tran_id}"]);
        ($this->check)($twice->id);
        ($this->run)(new SettleBookingDebtsJob);
        Pay::due(($this->book)('2027-01-18 12:00'), 120);
        Pay::wallet($this->user->id, 300);
        Pay::start($this->user, ($this->book)('2027-01-18 13:00')->id, true, BookingFixtures::FEE - 180);
    };
    $this->past = function (Closure $write): void {
        Pay::commitChecks();
        SmallAccount::aside(function () use ($write): void {
            DB::statement('SET session_replication_role = replica');
            $write();
            DB::statement('SET session_replication_role = origin');
        });
    };
    $this->run = function (object $job): void {
        app()->forgetScopedInstances();
        app()->call([$job, 'handle']);
    };
    $this->night = function (string $date = '2027-01-16'): void {
        $this->clock->set(CarbonImmutable::parse("{$date} 01:30", 'Asia/Dhaka'));
        ($this->run)(new NightlySumsJob);
    };
    $this->list = fn (string $kind = 'ledger'): array => MoneyDifference::query()->where('kind', $kind)->orderBy('id')->get()
        ->map(static fn (MoneyDifference $one): array => [DB::table('ledger_accounts')->where('id', $one->ledger_account_id)->value('code'), $one->expected_paisa, $one->found_paisa, $one->status])->all();
    $this->account = static fn (string $code): string => (string) DB::table('ledger_accounts')->where('code', $code)->value('id');
    $this->done = static fn (string $night = '2027-01-16'): bool => NightRun::query()->where('part', 'sums')->where('night', $night)->sole()->finished_at !== null;
});

afterEach(fn () => Str::createUuidsNormally());

it('finds nothing where everything is right, whatever waits', function (): void {
    ($this->everything)();
    expect(array_keys(array_intersect_key(Pay::balances(), array_flip([1200, 2100, 2210, 2220]))))->toBe([1200, 2100, 2210, 2220]);
    ($this->night)();
    expect(MoneyDifference::query()->where('kind', '<>', 'twice')->get()->toArray())->toBe([])->and(($this->done)())->toBeTrue();
});

it('lists one false row, once, and takes it off when it is right again', function (string $code, string $break, string $repair, int $more): void {
    ($this->everything)();
    ($this->past)(static fn () => DB::statement($break));
    $books = (int) DB::table('ledger_balances')->where('account_id', ($this->account)($code))->value('balance');
    ($this->night)();
    ($this->night)('2027-01-17');
    $isAudit = str_contains($break, 'ledger_balances');
    expect(($this->list)())->toBe([[$code, ($books + $more) * 100, $books * 100, 'open']])->and($isAudit)->toBe($more === -7);

    ($this->past)(static fn () => DB::statement($repair));
    ($this->night)('2027-01-18');
    expect(array_column(($this->list)(), 3))->toBe(['gone']);
})->with([
    'a due is gone' => ['1200-patient-dues-receivable', "UPDATE patient_dues SET status = 'waived', waived_by = payer_user_id, waive_reason = 'a false row'", "UPDATE patient_dues SET status = 'open'", -120],
    'a basket holds more of the wallet' => ['2220-patient-wallet-held', 'UPDATE checkouts SET wallet_used_taka = wallet_used_taka + 5, subtotal_taka = subtotal_taka + 5 WHERE wallet_used_taka > 0',
        'UPDATE checkouts SET wallet_used_taka = wallet_used_taka - 5, subtotal_taka = subtotal_taka - 5 WHERE wallet_used_taka > 0', 5],
    'a share is higher' => ['2100-doctor-payable-pending', 'UPDATE doctor_earnings SET share_taka = share_taka + 5 WHERE id = (SELECT id FROM doctor_earnings ORDER BY id LIMIT 1)',
        'UPDATE doctor_earnings SET share_taka = share_taka - 5 WHERE id = (SELECT id FROM doctor_earnings ORDER BY id LIMIT 1)', 5],
    'a refund sends less' => ['2210-refunds-owed', 'UPDATE refunds SET to_send_taka = to_send_taka - 5 WHERE to_send_taka > 0', 'UPDATE refunds SET to_send_taka = to_send_taka + 5 WHERE to_send_taka > 0', -5],
    'a held payment is forgotten' => ['2210-refunds-owed', "UPDATE payments SET status = 'expired' WHERE status = 'on_hold'", "UPDATE payments SET status = 'on_hold' WHERE hold_reason IS NOT NULL", -500],
    'a balance is not the sum of its lines' => ['2200-patient-wallet', "UPDATE ledger_balances SET balance = balance + 7 WHERE account_id = (SELECT id FROM ledger_accounts WHERE code = '2200-patient-wallet')",
        "UPDATE ledger_balances SET balance = balance - 7 WHERE account_id = (SELECT id FROM ledger_accounts WHERE code = '2200-patient-wallet')", -7],
]);

it('lists what stands on a list and in no account at all', function (): void {
    PatientDue::factory()->create(['amount_taka' => 80]);
    ($this->night)();
    expect(($this->list)())->toBe([['1200-patient-dues-receivable', 8000, 0, 'open']]);
});

it('keeps one row for an account that both checks find wrong, and the log says which ones did, with ids only', function (): void {
    $lines = [];
    Event::listen(MessageLogged::class, function (MessageLogged $line) use (&$lines): void {
        $lines[] = [$line->level, $line->message, $line->context];
    });
    ($this->everything)();
    $id = ($this->account)('1200-patient-dues-receivable');
    ($this->past)(static fn () => DB::table('ledger_balances')->where('account_id', $id)->update(['balance' => 200]));
    $lines = [];
    ($this->night)();
    expect(($this->list)())->toBe([['1200-patient-dues-receivable', 12000, 20000, 'open']])
        ->and($lines)->toBe([['error', 'payments.books_differ', ['account_id' => $id, 'checks' => ['lines', 'list']]]]);
});

it('takes a row off only when both checks have found the account right in the same night', function (): void {
    Exceptions::fake();
    ($this->everything)();
    $id = ($this->account)('2200-patient-wallet');
    ($this->past)(static fn () => DB::table('ledger_balances')->where('account_id', $id)->increment('balance', 7));
    ($this->night)();
    ($this->past)(static fn () => DB::table('ledger_balances')->where('account_id', $id)->decrement('balance', 7));

    SmallAccount::aside(fn () => DB::statement('ALTER TABLE doctor_earnings RENAME COLUMN clawed_back_taka TO nobody_knows'));
    ($this->night)('2027-01-17');
    Exceptions::assertReportedCount(1);
    expect(array_column(($this->list)(), 3))->toBe(['open'])->and(($this->done)('2027-01-17'))->toBeFalse();

    SmallAccount::aside(fn () => DB::statement('ALTER TABLE doctor_earnings RENAME COLUMN nobody_knows TO clawed_back_taka'));
    $this->clock->advance('61 minutes');
    Queue::fake();
    ($this->run)(new SweepMoneyJob);
    Queue::assertPushedOn(QueueName::Reports->value, NightlySumsJob::class);
    ($this->run)(new NightlySumsJob);
    expect(array_column(($this->list)(), 3))->toBe(['gone'])->and(($this->done)('2027-01-17'))->toBeTrue();
});

it('opens a sum again that a person closed and that is still wrong', function (): void {
    ($this->everything)();
    ($this->past)(static fn () => DB::statement("UPDATE patient_dues SET status = 'waived', waived_by = payer_user_id, waive_reason = 'a false row'"));
    ($this->night)();
    MoneyDifference::query()->where('kind', 'ledger')->update(['status' => 'solved', 'solved_by' => $this->user->id, 'solved_at' => $this->clock->now(), 'note' => 'I looked and it is right']);
    ($this->night)('2027-01-17');
    expect(array_column(($this->list)(), 3))->toBe(['solved', 'open']);
});

it('lists unused money that has no refund row for more than an hour, until it has one', function (): void {
    $slot = BookingFixtures::slot($this->doctor, '2027-01-18 09:00');
    $payment = Payment::query()->findOrFail(Pay::start($this->user, Pay::booked($this->user, $this->person->id, $slot)->id)->paymentId);
    Pay::runOut($this->clock, Booking::query()->sole());
    // Somebody else has the time now.
    [$other, $person] = BookingFixtures::signedUp();
    Pay::booked($other, $person->id, $slot);
    $this->bank->tries[$payment->tran_id] = [Bank::paid($payment->tran_id)];
    $this->clock->set(CarbonImmutable::parse('2027-01-16 00:31', 'Asia/Dhaka'));
    expect(($this->check)($payment->id)->unused_reason)->toBe('too_late');
    ($this->night)();
    expect(($this->list)('unused_waits'))->toBe([]);
    ($this->night)('2027-01-17');
    expect(($this->list)('unused_waits'))->toBe([[null, 50000, 0, 'open']])->and(($this->list)())->toBe([]);
    ($this->run)(new SettleBookingDebtsJob);
    ($this->night)('2027-01-18');
    expect(($this->list)('unused_waits'))->toBe([[null, 50000, 0, 'gone']]);
});

it('lists a paper whose lines are not its sum, and no paper that is right', function (): void {
    $right = Invoice::factory()->create(['total_taka' => 500]);
    $wrong = Invoice::factory()->create(['total_taka' => 500]);
    $empty = Invoice::factory()->create(['total_taka' => 60]);
    foreach ([[$right->id, 300, 1], [$right->id, 200, 2], [$wrong->id, 300, 1], [$wrong->id, 199, 2]] as [$paperId, $taka, $sort]) {
        DB::table('invoice_lines')->insert(['invoice_id' => $paperId, 'description' => 'a line', 'amount_taka' => $taka, 'vat_class' => 'exempt', 'sort' => $sort]);
    }
    ($this->night)();
    ($this->night)('2027-01-17');
    expect(MoneyDifference::query()->where('kind', 'paper')->orderBy('invoice_id')->get()->map(static fn (MoneyDifference $one): array => [$one->invoice_id, $one->expected_paisa, $one->found_paisa, $one->status])->all())
        ->toBe([[$wrong->id, 50000, 49900, 'open'], [$empty->id, 6000, 0, 'open']]);
});

it('keeps a wrong paper on the list when it is older than the days that are read, until its lines add up', function (): void {
    $line = static fn (string $paperId, int $taka, int $sort): bool => DB::table('invoice_lines')->insert(['invoice_id' => $paperId, 'description' => 'a line', 'amount_taka' => $taka, 'vat_class' => 'exempt', 'sort' => $sort]);
    $wrong = Invoice::factory()->create(['total_taka' => 500]);
    $line($wrong->id, 499, 1);
    $state = static fn (): array => MoneyDifference::query()->where('kind', 'paper')->get()->map(static fn (MoneyDifference $one): array => [$one->invoice_id, $one->status])->all();
    ($this->night)();
    expect($state())->toBe([[$wrong->id, 'open']]);

    ($this->night)('2027-01-30');
    expect($state())->toBe([[$wrong->id, 'open']]);

    $line($wrong->id, 1, 2);
    ($this->night)('2027-01-31');
    expect($state())->toBe([[$wrong->id, 'gone']]);
});

it('runs while the bank is silent, books nothing and asks nobody', function (): void {
    ($this->everything)();
    $this->bank->calls = [];
    $this->bank->silent = ['ask'];
    [$entries, $lines] = [DB::table('journal_entries')->count(), DB::table('journal_lines')->count()];
    ($this->night)();
    expect(($this->done)())->toBeTrue()->and($this->bank->calls)->toBe([])->and([DB::table('journal_entries')->count(), DB::table('journal_lines')->count()])->toBe([$entries, $lines]);
});

it('runs once a night, on the queue of the long jobs', function (): void {
    ($this->night)();
    $first = NightRun::query()->sole();
    $this->clock->advance('1 hour');
    ($this->run)(new NightlySumsJob);
    expect(NightRun::query()->sole()->finished_at?->equalTo($first->finished_at))->toBeTrue();

    $events = array_values(array_filter(app(Schedule::class)->events(), static fn ($event): bool => $event->description === NightlySumsJob::class));
    expect($events)->toHaveCount(1)->and([$events[0]->expression, $events[0]->timezone])->toBe(['30 1 * * *', 'Asia/Dhaka'])
        ->and((new NightlySumsJob)->queue)->toBe(QueueName::Reports->value)->and((new NightlySumsJob)->timeout)->toBe(300);
});

it('reads only what is open, by an index, among thousands of old rows', function (string $list, array $indexes): void {
    /** The old rows of years: copies of one that is over, past the guards. */
    $old = static function (string $table, array $new): void {
        $columns = implode(', ', DB::table('information_schema.columns')->where('table_schema', 'public')->where('table_name', $table)->where('is_generated', 'NEVER')->pluck('column_name')->all());
        $ids = array_column(DB::select("SELECT DISTINCT a.attname AS name FROM pg_index i JOIN pg_attribute a ON a.attrelid = i.indrelid AND a.attnum = ANY (i.indkey)
            WHERE i.indisunique AND i.indrelid = ?::regclass AND a.atttypid = 'uuid'::regtype AND a.attname <> 'id'", [$table]), 'name');
        $fresh = implode(', ', ["'id', uuidv7(interval '-2 years' + n * interval '1 minute')", ...array_map(static fn (string $column): string => "'{$column}', CASE WHEN x.{$column} IS NOT NULL THEN uuidv7() END", $ids),
            ...array_map(static fn (string $column, string $sql): string => "'{$column}', {$sql}", array_keys($new), $new)]);
        DB::statement("INSERT INTO {$table} ({$columns}) SELECT {$columns} FROM (SELECT (jsonb_populate_record(NULL::{$table}, to_jsonb(x) || jsonb_build_object({$fresh}))).*
            FROM (SELECT * FROM {$table} ORDER BY id LIMIT 1) x, generate_series(1, 4000) n) y");
        DB::statement("ANALYZE {$table}");
    };
    $payment = ($this->pay)('2027-01-18 09:00');
    PatientDue::factory()->create();
    Refund::factory()->walkedTo('failed')->create(['checkout_id' => $payment->checkout_id, 'payment_id' => $payment->id, 'amount_taka' => 1, 'cash_taka' => 1, 'to_send_taka' => 0]);
    Invoice::factory()->create();
    ($this->past)(static function () use ($old): void {
        DB::statement("UPDATE patient_dues SET status = 'waived', waived_by = payer_user_id, waive_reason = 'a false row'");
        DB::statement("UPDATE checkouts SET status = 'paid'");
        $old('patient_dues', ['payer_user_id' => 'uuidv7()', 'person_id' => 'uuidv7()']);
        $old('checkouts', ['payer_user_id' => 'uuidv7()', 'person_id' => 'uuidv7()']);
        $old('payments', ['tran_id' => "'OLD' || n", 'gateway_bank_tran_id' => "'BANK' || n", 'checkout_id' => 'uuidv7()', 'paid_at' => "now() - interval '2 years' + n * interval '1 minute'"]);
        $old('refunds', ['gateway_refund_no' => "'NO' || n", 'payment_id' => 'uuidv7()']);
        $old('invoices', ['number' => "'RCT-2020-' || lpad(n::text, 6, '0')"]);
    });
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = [$query->sql, $query->bindings];
    });
    app(SumLists::class)->{$list}();
    expect($queries)->toHaveCount(1);
    $plan = implode("\n", array_column(DB::select('EXPLAIN '.$queries[0][0], $queries[0][1]), 'QUERY PLAN'));
    foreach ($indexes as $index) {
        expect($plan)->toMatch("/{$index}/");
    }
    expect($plan)->not->toMatch('/Seq Scan on (patient_dues|checkouts|payments|refunds|invoices|doctor_earnings)/');
})->with([
    'dues' => ['dues', ['patient_dues_(open|status)_index']],
    'wallet money at the bank' => ['walletHeld', ['checkouts_expires_at_index']],
    'owed back' => ['owedBack', ['refunds_queue_index', 'payments_on_hold_index', 'payments_unused_entry_id_unique']],
    'unused money' => ['unusedWaits', ['payments_unused_entry_id_unique']],
    'papers' => ['papers', ['invoices_pkey']],
]);

it('reads the shares that are not released by their index', function (): void {
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = [$query->sql, $query->bindings];
    });
    app(SumLists::class)->shares();
    expect($queries)->toHaveCount(1)->and(IndexPlan::of(...$queries[0]))->toContain('doctor_earnings_not_released_index');
});
