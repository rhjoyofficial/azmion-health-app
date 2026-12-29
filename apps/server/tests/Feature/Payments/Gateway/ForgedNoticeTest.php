<?php

declare(strict_types=1);

use App\Core\Notify\Models\Notification;
use App\Modules\Payments\Jobs\CheckPaymentJob;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentEvent;
use App\Modules\Payments\Support\MoneyNotices;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\SslCommerzFake as Bank;

uses(RefreshDatabase::class);

/*
 * T2 and T4 of plan-WP-13: a notice is a hint. Whatever it says, only our own question to the bank decides. Here the whole way is walked:
 * a tap on "pay", the page of the bank, a notice from outside, the job, the books.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    $this->bank = Bank::boot();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = CalendarFixtures::doctor();
    $this->book = function (string $at): Payment {
        $booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, $at));

        return Payment::query()->findOrFail(Pay::start($this->user, $booking->id)->paymentId);
    };
    $this->payment = ($this->book)('2027-01-17 09:00');
    Queue::fake([CheckPaymentJob::class]);
    // As the bank does it: a form, no session, no token.
    $this->tell = fn (array $body): TestResponse => $this->call('POST', '/webhooks/sslcommerz/ipn', server: ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], content: http_build_query($body));
    $this->run = function (): Payment {
        foreach (Queue::pushed(CheckPaymentJob::class) as $job) {
            app()->forgetScopedInstances();
            app()->call([$job, 'handle']);
        }
        Pay::commitChecks();

        return $this->payment->refresh();
    };
});

it('ForgedNotice: right number, right sum, right signature, and the bank says no: nothing is confirmed', function (array $tries): void {
    $this->bank->tries[$this->payment->tran_id] = array_map(fn (string $state): array => Bank::notPaid($this->payment->tran_id, $state), $tries);
    ($this->tell)(Bank::notice($this->payment->tran_id))->assertOk();
    $payment = ($this->run)();

    expect($payment->status)->not->toBe('paid')->and($payment->confirmed_paisa)->toBeNull()->and(DB::table('bookings')->value('status'))->toBe('pending_payment')
        ->and(Pay::balances())->toBe([])->and($this->bank->kinds())->toBe(['page', 'validation', 'ask']);
})->with([[[]], [['FAILED']], [['PENDING']], [['UNATTEMPTED']]]);

it('writes down a wrong signature and asks nobody', function (): void {
    ($this->tell)(Bank::notice($this->payment->tran_id, [], 'another password'))->assertOk();
    ($this->tell)([...Bank::notice($this->payment->tran_id), 'amount' => '1.00'])->assertOk();

    expect(PaymentEvent::query()->pluck('signature_ok')->all())->toBe([false, false]);
    Queue::assertNothingPushed();
});

it('settles when the bank says yes itself, and the sum of the notice counts for nothing', function (): void {
    $this->bank->tries[$this->payment->tran_id] = [Bank::paid($this->payment->tran_id)];
    ($this->tell)(Bank::notice($this->payment->tran_id, ['amount' => '1.00', 'currency_amount' => '1.00', 'status' => 'FAILED']))->assertOk()->assertHeader('Cache-Control', 'no-store, private');

    expect(($this->run)()->status)->toBe('paid')->and($this->payment->card_brand)->toBe('VISA')->and(DB::table('bookings')->value('status'))->toBe('confirmed')
        ->and(Pay::balances())->toBe([1100 => 500, 2100 => 400, 4110 => 100]);
});

it('Replay: the validation of one payment, sent with the number of another, pays nothing', function (): void {
    $paid = $this->payment;
    $other = ($this->book)('2027-01-18 09:00');
    $this->bank->tries[$paid->tran_id] = [Bank::paid($paid->tran_id)];
    $this->bank->validations['2701151205001VaLiD0000000000'] = [...Bank::paid($paid->tran_id, ['status' => 'VALIDATED']), 'APIConnect' => 'DONE'];
    ($this->tell)(Bank::notice($other->tran_id))->assertOk();
    ($this->run)();

    expect($other->refresh()->status)->toBe('pending')->and($paid->refresh()->status)->toBe('pending')->and(Pay::balances())->toBe([]);
});

it('settles once when the same notice comes ten times', function (): void {
    $this->bank->tries[$this->payment->tran_id] = [Bank::paid($this->payment->tran_id)];
    foreach (range(1, 10) as $ignored) {
        ($this->tell)(Bank::notice($this->payment->tran_id))->assertOk();
        ($this->run)();
    }
    expect($this->payment->refresh()->status)->toBe('paid')->and(Payment::query()->count())->toBe(1)->and(Pay::balances())->toBe([1100 => 500, 2100 => 400, 4110 => 100]);
});

it('records money that comes after the kept time, and gives it back', function (): void {
    $tranId = $this->payment->tran_id;
    ($this->tell)(Bank::notice($tranId, ['status' => 'FAILED', 'val_id' => '']));
    $this->bank->tries[$tranId] = [Bank::notPaid($tranId)];
    expect(($this->run)()->status)->toBe('failed');

    $this->clock->advance('3 days');
    $this->bank->tries[$tranId][] = Bank::paid($tranId, ['tran_date' => '2027-01-18 11:59:00']);
    ($this->tell)(Bank::notice($tranId))->assertOk();
    // Money is never thrown away, whatever became of the booking.
    expect(($this->run)()->status)->toBe('paid')->and($this->payment->gateway_bank_tran_id)->toBe('2701151205001BaNk0000000000')->and(Pay::balances()[1100])->toBe(500);
});

it('a second money under one number has a row of its own and goes back', function (): void {
    $tranId = $this->payment->tran_id;
    $this->bank->tries[$tranId] = [Bank::paid($tranId, ['bank_tran_id' => 'B2', 'val_id' => 'V2', 'tran_date' => '2027-01-15 12:09:00']), Bank::paid($tranId, ['bank_tran_id' => 'B1', 'val_id' => 'V1'])];
    ($this->tell)(Bank::notice($tranId));
    ($this->run)();

    expect(Payment::query()->orderBy('gateway_bank_tran_id')->get()->map(fn (Payment $one): array => [$one->gateway_bank_tran_id, $one->status, $one->unused_reason])->all())
        ->toBe([['B1', 'paid', null], ['B2', 'paid', 'paid_twice']])->and(Pay::refunds())->toBe([['paid_twice', 'approved', 500, 0, 500]]);
});

it('says 200 to a number that is not ours, and writes no row', function (mixed $tranId): void {
    Log::spy();
    ($this->tell)(['tran_id' => $tranId, 'status' => 'VALID'])->assertOk();
    expect(PaymentEvent::query()->count())->toBe(0);
    Queue::assertNothingPushed();
    Log::shouldHaveReceived('info')->once();
})->with(['PSOMEBODYELSE', '', [['a' => 'b']], str_repeat('x', 5000), "P' OR 1=1 --", "\0", '0194b3a0-0000-7000-8000-0000000000aa']);

it('does not mix up the companies: a number of the practice bank is not known here', function (): void {
    ($this->tell)(Bank::notice(Bank::payment(['gateway' => 'practice'])->tran_id))->assertOk();
    expect(PaymentEvent::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('takes no more than 16 KB and no thousand fields', function (): void {
    ($this->tell)([...Bank::notice($this->payment->tran_id), 'value_a' => str_repeat('a', 16_384)])->assertStatus(413);
    ($this->tell)([...Bank::notice($this->payment->tran_id), ...array_fill_keys(array_map(fn (int $i): string => "f{$i}", range(1, 1500)), '1')])->assertStatus(413);
    expect(PaymentEvent::query()->count())->toBe(0);
});

it('listens only to the senders on the list, if there is one', function (array $senders, int $status, int $rows): void {
    Pay::set('payments.sslcommerz_ipn_ips', $senders);
    app()->forgetScopedInstances();
    ($this->tell)(Bank::notice($this->payment->tran_id))->assertStatus($status);
    expect(PaymentEvent::query()->count())->toBe($rows)->and(Queue::pushed(CheckPaymentJob::class))->toHaveCount($rows);
})->with([
    'no list' => [[], 200, 1], 'somebody else' => [['103.26.139.0/24'], 403, 0], 'the sender' => [['103.26.139.0/24', '127.0.0.1'], 200, 1], 'the network of the sender' => [['127.0.0.0/8'], 200, 1],
]);

it('is heard while no new payment may start: nobody loses money because we closed the door', function (): void {
    Pay::set('payments.enabled', false);
    config(['payments.gateway' => 'off']);
    app()->forgetScopedInstances();
    $this->bank->tries[$this->payment->tran_id] = [Bank::paid($this->payment->tran_id)];
    ($this->tell)(Bank::notice($this->payment->tran_id))->assertOk();
    expect(($this->run)()->status)->toBe('paid')->and(Notification::query()->where('template_key', MoneyNotices::PAID)->count())->toBe(1);
});

it('NoticeFlood: a flood asks the bank once in ten seconds, keeps a small diary, and the last word is not lost', function (): void {
    // The jobs are pushed for real here, to see what waits.
    Queue::fake();
    Cache::flush();
    foreach (range(1, 80) as $ignored) {
        ($this->tell)(Bank::notice($this->payment->tran_id))->assertOk();
    }
    foreach (range(1, 80) as $ignored) {
        ($this->tell)(Bank::notice($this->payment->tran_id, [], 'wrong'))->assertOk();
    }
    $waiting = Queue::pushed(CheckPaymentJob::class);
    expect(PaymentEvent::query()->where('signature_ok', true)->count())->toBe(50)->and(PaymentEvent::query()->where('signature_ok', false)->count())->toBe(50)
        // One that asks now. The second was sent for ten seconds later, and is held back because the first one still waits.
        ->and($waiting->count())->toBe(1);
});

it('is limited: the 301st call of a minute is refused', function (): void {
    foreach (range(1, 300) as $ignored) {
        $status = ($this->tell)(['tran_id' => 'PNOBODY'])->getStatusCode();
    }
    expect($status)->toBe(200)->and(($this->tell)(Bank::notice($this->payment->tran_id))->getStatusCode())->toBe(429)->and(PaymentEvent::query()->count())->toBe(0);

    // Counted for each sender: a stranger who uses up the minute does not shut out the bank.
    $this->withServerVariables(['REMOTE_ADDR' => '103.26.139.87']);
    ($this->tell)(Bank::notice($this->payment->tran_id))->assertOk();
    expect(PaymentEvent::query()->sole()->signature_ok)->toBeTrue();
});
