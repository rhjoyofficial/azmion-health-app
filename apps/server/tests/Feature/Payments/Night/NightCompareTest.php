<?php

declare(strict_types=1);

use App\Core\Notify\Models\Notification;
use App\Modules\Booking\Models\Booking;
use App\Modules\Payments\Gateway\PaymentDiary;
use App\Modules\Payments\Jobs\CheckPaymentJob;
use App\Modules\Payments\Jobs\NightlyCompareJob;
use App\Modules\Payments\Models\MoneyDifference;
use App\Modules\Payments\Models\NightRun;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Support\MoneyNotices;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\SmallAccount;
use Tests\Support\SslCommerzFake as Bank;

/*
 * What the night does with an answer of the bank (plan-WP-13 decisions 41 and 42). It only compares: money we do not know goes to
 * CheckPaymentJob, which asks in full and settles, and what does not agree stands on the list once, until both sides are equal.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    Str::createUuidsUsing(fn () => Uuid::uuid7($this->clock->now()));
    $this->bank = Bank::boot();
    Queue::fake();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = CalendarFixtures::doctor();
    $this->start = function (string $at = '2027-01-19 09:00'): Payment {
        $booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, $at));

        return Payment::query()->findOrFail(Pay::start($this->user, $booking->id)->paymentId);
    };
    /** What the bank knows under the number of this payment: one money each, with its own number there. */
    $this->knows = function (Payment $payment, string ...$sums): void {
        $this->bank->tries[$payment->tran_id] = array_map(static fn (int $i, string $sum): array => Bank::paid($payment->tran_id,
            ['amount' => $sum, 'currency_amount' => $sum, 'bank_tran_id' => "BANK{$i}{$payment->tran_id}", 'tran_date' => "2027-01-15 12:0{$i}:00"]), array_keys($sums), $sums);
    };
    $this->check = function (Payment $payment): Payment {
        app()->forgetScopedInstances();
        app()->call([new CheckPaymentJob($payment->id), 'handle']);

        return $payment->refresh();
    };
    /** Half past one of this night until it is done. Whom it sent to be asked in full. */
    $this->compare = function (string $date = '2027-01-16'): array {
        $this->clock->set(CarbonImmutable::parse("{$date} 01:30", 'Asia/Dhaka'));
        Queue::fake();
        NightlyCompareJob::dispatch();
        $sent = [];
        while (($job = Queue::pushed(NightlyCompareJob::class)->first()) !== null) {
            Queue::fake();
            app()->forgetScopedInstances();
            app()->call([$job, 'handle']);
            array_push($sent, ...Queue::pushed(CheckPaymentJob::class)->map(static fn (CheckPaymentJob $one): string => $one->paymentId)->all());
        }

        return $sent;
    };
    /** The same, and the workers do what it sent. */
    $this->night = function (string $date = '2027-01-16'): void {
        foreach (($this->compare)($date) as $id) {
            ($this->check)(Payment::query()->findOrFail($id));
        }
        Pay::commitChecks();
    };
    $this->list = fn (): array => MoneyDifference::query()->orderBy('found_at')->orderBy('id')->get()
        ->map(static fn (MoneyDifference $one): array => [$one->kind, $one->payment_id, $one->expected_paisa, $one->found_paisa, $one->status])->all();
});

afterEach(fn () => Str::createUuidsNormally());

it('hands money that no notice told us about to the full question, and that buys the consult', function (): void {
    $payment = ($this->start)();
    ($this->knows)($payment, '500.00');
    // The kept time runs until noon and ten minutes; here only the night asks.
    DB::table('bookings')->update(['pay_by' => '2027-01-17 00:00:00+06']);
    DB::table('slots')->where('status', 'held')->update(['hold_expires_at' => '2027-01-17 00:00:00+06']);
    expect(($this->compare)())->toBe([$payment->id])->and($payment->refresh()->status)->toBe('pending')->and(($this->list)())->toBe([])->and(Pay::balances()[1100] ?? 0)->toBe(0);
    ($this->check)($payment);
    Pay::commitChecks();
    expect($payment->refresh()->status)->toBe('paid')->and(Booking::query()->sole()->status)->toBe('confirmed')->and(Pay::balances()[1100])->toBe(500);
});

it('lets the full answer count, not the short one of the night', function (array $full, string $reason): void {
    $payment = ($this->start)();
    ($this->knows)($payment, '500.00');
    // A notice named the validation; the full question asks about that too.
    $number = $this->bank->tries[$payment->tran_id][0]['bank_tran_id'];
    $this->call('POST', '/webhooks/sslcommerz/ipn', server: ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], content: http_build_query(Bank::notice($payment->tran_id, ['bank_tran_id' => $number])))->assertOk();
    expect(app(PaymentDiary::class)->validationId($payment))->not->toBeNull();
    $this->bank->validations['2701151205001VaLiD0000000000'] = ['APIConnect' => 'DONE', ...Bank::paid($payment->tran_id, ['bank_tran_id' => $number, ...$full])];
    ($this->night)();
    expect([$payment->refresh()->status, $payment->hold_reason])->toBe(['on_hold', $reason])->and($this->bank->kinds())->toBe(['page', 'ask', 'validation', 'ask']);
})->with([
    'another amount' => [['amount' => '450.00', 'currency_amount' => '450.00'], 'amount'],
    'a risk' => [['risk_level' => '1', 'risk_title' => 'Risky'], 'risk'],
]);

it('writes nothing when both sides agree, moves no taka, and asks once', function (): void {
    $payment = ($this->start)();
    ($this->knows)($payment, '500.00');
    ($this->check)($payment);
    $books = Pay::balances();
    $this->bank->calls = [];
    ($this->night)();
    ($this->night)('2027-01-17');
    expect(($this->list)())->toBe([])->and(Pay::balances())->toBe($books)->and(DB::table('payments')->count())->toBe(1)->and($this->bank->calls)->toHaveCount(1);
});

it('lists money of the bank that is still not settled here a day later, and takes it off when it is', function (): void {
    [$stuck, $other] = [($this->start)('2027-01-19 09:00'), ($this->start)('2027-01-20 09:00')];
    ($this->knows)($stuck, '500.00');
    ($this->knows)($other, '500.00');
    SmallAccount::aside(fn () => DB::unprepared("CREATE FUNCTION pg_temp.stuck() RETURNS trigger LANGUAGE plpgsql AS 'BEGIN RAISE EXCEPTION ''stuck''; END';
        CREATE TRIGGER stuck BEFORE UPDATE OF status ON payments FOR EACH ROW WHEN (NEW.id = '{$stuck->id}') EXECUTE FUNCTION pg_temp.stuck()"));
    expect(($this->compare)())->toBe([$stuck->id, $other->id])->and(($this->list)())->toBe([]);
    ($this->check)($other);
    expect(fn () => ($this->check)($stuck))->toThrow(QueryException::class);
    expect(($this->compare)('2027-01-17'))->toBe([$stuck->id])->and(($this->list)())->toBe([['bank_only', $stuck->id, 0, 50000, 'open']]);

    SmallAccount::aside(fn () => DB::statement('DROP TRIGGER stuck ON payments'));
    ($this->check)($stuck);
    ($this->night)('2027-01-18');
    expect(($this->list)())->toBe([['bank_only', $stuck->id, 0, 50000, 'gone']])->and($stuck->refresh()->status)->toBe('paid');
});

it('lists a payment that is paid here and unknown to the bank, once, until the bank knows it', function (): void {
    $payment = ($this->start)();
    ($this->knows)($payment, '500.00');
    ($this->check)($payment);
    $this->bank->tries = [];
    ($this->night)();
    $row = MoneyDifference::query()->sole();
    ($this->night)('2027-01-17');
    ($this->night)('2027-01-18');
    expect(($this->list)())->toBe([['ours_only', $payment->id, 50000, 0, 'open']])->and($row->refresh()->found_at->equalTo('2027-01-15 19:30:00'))->toBeTrue()
        ->and($row->last_seen_at->equalTo('2027-01-17 19:30:00'))->toBeTrue()->and($payment->refresh()->status)->toBe('paid');

    ($this->knows)($payment, '500.00');
    ($this->night)('2027-01-19');
    expect(($this->list)())->toBe([['ours_only', $payment->id, 50000, 0, 'gone']]);
    ($this->night)('2027-01-20');
    expect(NightRun::query()->where('night', '2027-01-20')->where('part', 'paid')->sole()->asked)->toBe(0);
});

it('lists a payment that somebody set to paid behind the back of the app', function (): void {
    $payment = ($this->start)();
    DB::table('payments')->where('id', $payment->id)->update(['status' => 'paid', 'paid_at' => $this->clock->now(), 'page_address_enc' => null]);
    ($this->night)();
    expect(($this->list)())->toBe([['ours_only', $payment->id, 50000, 0, 'open']]);
});

it('lists another sum or currency than the bank says today', function (array $says, int $found): void {
    $payment = ($this->start)();
    ($this->knows)($payment, '500.00');
    ($this->check)($payment);
    $good = $this->bank->tries;
    $this->bank->tries[$payment->tran_id][0] = [...$good[$payment->tran_id][0], ...$says];
    ($this->night)();
    expect(($this->list)())->toBe([['amount', $payment->id, 50000, $found, 'open']]);
    $this->bank->tries = $good;
    ($this->night)('2027-01-17');
    expect(($this->list)()[0][4])->toBe('gone');
})->with(['another sum' => [['amount' => '450.00', 'currency_amount' => '450.00'], 45000], 'another currency' => [['currency_type' => 'USD', 'currency_amount' => '5.00'], 0]]);

it('never calls a currency that is missing or cannot be read equal: nothing is known, and it is asked again', function (mixed $currency): void {
    $payment = ($this->start)();
    ($this->knows)($payment, '500.00');
    ($this->check)($payment);
    $this->bank->tries[$payment->tran_id][0]['currency'] = $currency;
    ($this->night)();
    expect(($this->list)())->toBe([])->and($payment->refresh()->compared_at)->toBeNull();
})->with([[null], [''], ['taka'], [['BDT']]]);

it('leaves the row of a held payment open, writes no second one, and does not open it again after a person closed it', function (): void {
    $payment = ($this->start)();
    ($this->knows)($payment, '499.50');
    expect(($this->check)($payment)->status)->toBe('on_hold');
    ($this->night)();
    expect(($this->list)())->toBe([['amount', $payment->id, 50000, 49950, 'open']])
        ->and(MoneyDifference::query()->sole()->last_seen_at->equalTo($this->clock->now()))->toBeTrue();

    MoneyDifference::query()->update(['status' => 'solved', 'solved_by' => $this->user->id, 'solved_at' => $this->clock->now(), 'note' => 'given back in the panel']);
    ($this->night)('2027-01-17');
    expect(($this->list)())->toHaveCount(1)->and(($this->list)()[0][4])->toBe('solved');
});

it('does not open what a person closed while it stays as it was, and does when it becomes another sum', function (): void {
    $payment = ($this->start)();
    ($this->knows)($payment, '500.00');
    ($this->check)($payment);
    ($this->knows)($payment, '450.00');
    ($this->night)();
    MoneyDifference::query()->update(['status' => 'solved', 'solved_by' => $this->user->id, 'solved_at' => $this->clock->now(), 'note' => 'a mistake of the bank']);
    foreach (['450.00' => 1, '400.00' => 2] as $sum => $rows) {
        ($this->knows)($payment, $sum);
        DB::table('payments')->update(['compared_at' => null]);
        ($this->night)($rows === 1 ? '2027-01-17' : '2027-01-18');
        expect(($this->list)())->toHaveCount($rows);
    }
});

it('shows two payments under one number as a sign until the second one is back, and calls neither of them unknown', function (): void {
    $payment = ($this->start)();
    ($this->knows)($payment, '500.00', '500.00');
    ($this->check)($payment);
    $second = Payment::query()->whereKeyNot($payment->id)->sole();
    ($this->night)();
    ($this->night)('2027-01-17');
    expect(($this->list)())->toBe([['twice', $payment->id, 50000, 100000, 'open']])->and($second->unused_reason)->toBe('paid_twice');

    DB::table('payments')->where('id', $second->id)->update(['status' => 'refunded']);
    ($this->night)('2027-01-18');
    expect(($this->list)()[0][4])->toBe('gone');
});

it('hears of a second payment under the number of a paid one, and has it settled', function (): void {
    $payment = ($this->start)();
    ($this->knows)($payment, '500.00');
    ($this->check)($payment);
    ($this->knows)($payment, '500.00', '500.00');
    ($this->night)();
    expect(Payment::query()->whereKeyNot($payment->id)->sole()->unused_reason)->toBe('paid_twice');
});

it('writes nothing about a payment that was settled while the bank was asked', function (): void {
    $payment = ($this->start)();
    $this->bank->meanwhile = function () use ($payment): void {
        $this->bank->meanwhile = null;
        DB::table('payments')->where('id', $payment->id)->update(['status' => 'paid', 'paid_at' => $this->clock->now(), 'gateway_bank_tran_id' => 'N', 'confirmed_paisa' => 50000, 'page_address_enc' => null]);
    };
    ($this->night)();
    expect(($this->list)())->toBe([])->and($payment->refresh()->compared_at)->toBeNull();
});

it('goes on with the others when one cannot be written down, says so, and takes that one again', function (): void {
    Exceptions::fake();
    $payments = [($this->start)('2027-01-19 09:00'), ($this->start)('2027-01-20 09:00')];
    foreach ($payments as $payment) {
        ($this->knows)($payment, '500.00');
        ($this->check)($payment);
    }
    $this->bank->tries = [];
    SmallAccount::aside(fn () => DB::unprepared("CREATE FUNCTION pg_temp.stuck() RETURNS trigger LANGUAGE plpgsql AS 'BEGIN RAISE EXCEPTION ''stuck''; END';
        CREATE TRIGGER stuck BEFORE INSERT ON money_differences FOR EACH ROW WHEN (NEW.payment_id = '{$payments[0]->id}') EXECUTE FUNCTION pg_temp.stuck()"));
    ($this->night)();
    Exceptions::assertReportedCount(1);
    expect(array_column(($this->list)(), 1))->toBe([$payments[1]->id]);
    SmallAccount::aside(fn () => DB::statement('DROP TRIGGER stuck ON money_differences'));
    ($this->night)('2027-01-17');
    expect(($this->list)())->toHaveCount(2);
});

it('tells finance once in a night that something new does not agree', function (): void {
    $finance = OfficeFixtures::office(['FIN'], 'Ann Office');
    $told = static fn (): int => Notification::query()->where('user_id', $finance->id)->where('template_key', MoneyNotices::FOR_FINANCE_DIFFERENCE)->count();
    foreach (['2027-01-19 09:00', '2027-01-20 09:00'] as $at) {
        $payment = ($this->start)($at);
        ($this->knows)($payment, '500.00');
        ($this->check)($payment);
    }
    $this->bank->tries = [];
    ($this->night)();
    expect(($this->list)())->toHaveCount(2)->and($told())->toBe(1);
    ($this->night)('2027-01-17');
    expect($told())->toBe(1);
});
