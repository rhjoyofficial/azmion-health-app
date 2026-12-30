<?php

declare(strict_types=1);

use App\Modules\Payments\Actions\Approvals\DecideApproval;
use App\Modules\Payments\Actions\Refunds\RetryRefund;
use App\Modules\Payments\Actions\Refunds\SettleBookingDebts;
use App\Modules\Payments\Actions\Refunds\TellPanel;
use App\Modules\Payments\Jobs\CheckPaymentJob;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Support\MoneyNotices;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\RefundFixtures as Back;
use Tests\Support\SslCommerzFake as Bank;

uses(RefreshDatabase::class);

/*
 * A refund that is tried again has more than one number at the bank (plan-WP-13 decisions 24 and 25). Two people read "not arrived" in its
 * panel, and later the bank pays that one after all. So the earlier numbers are asked too: before the next one is sent, and when the
 * newest one came to nothing. No call leaves the house: the answers are written here.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    Queue::fake([CheckPaymentJob::class]);
    $this->bank = Bank::boot();
    [$this->ann, $this->ben] = [OfficeFixtures::office(['FIN'], 'Ann Office'), OfficeFixtures::office(['FIN'], 'Ben Office')];
    [$this->user, $person] = BookingFixtures::signedUp();
    $booking = Pay::booked($this->user, $person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00'));
    $id = (string) Pay::start($this->user, $booking->id)->paymentId;
    $payment = Payment::query()->findOrFail($id);
    $this->bank->tries[$payment->tran_id] = [Bank::paid($payment->tran_id)];
    app()->forgetScopedInstances();
    app()->call([new CheckPaymentJob($id), 'handle']);
    $payment->refresh();
    MyBookingFixtures::cancel($this->user, $booking->id, 10000, 'original_method');
    app(SettleBookingDebts::class)->handle($booking->id);

    /** What the bank says about each of its numbers. The first refund gets BANK-1, the second BANK-2. */
    $this->says = [];
    $about = ['APIConnect' => 'DONE', 'bank_tran_id' => $payment->gateway_bank_tran_id];
    $this->bank->meanwhile = function (string $kind) use ($about, $payment): void {
        $calls = array_filter($this->bank->calls, static fn (array $call): bool => $call['kind'] === 'refund');
        if ($kind === 'refund') {
            $this->bank->refund = [...$about, 'trans_id' => $payment->tran_id, 'status' => 'success', 'errorReason' => '', 'refund_ref_id' => 'BANK-'.count($calls)];
        }
        if ($kind === 'refund_state') {
            $ref = $this->bank->calls[array_key_last($this->bank->calls)]['fields']['refund_ref_id'];
            $this->bank->refundState = [...$about, 'tran_id' => $payment->tran_id, 'refund_ref_id' => $ref, 'initiated_on' => '2027-01-15 12:00:00', 'refunded_on' => '2027-01-17 12:00:00',
                'status' => $this->says[$ref]];
        }
    };
    $this->sent = fn (): int => count(array_filter($this->bank->calls, static fn (array $call): bool => $call['kind'] === 'refund'));
    $this->go = function (int $days): void {
        foreach (range(1, $days * 4) as $ignored) {
            $this->clock->advance('6 hours');
            Back::due();
        }
    };
    $this->states = fn (): array => array_column(Pay::refunds(), 1);
    /** The newest refund: sent, cancelled by the bank, and two people read in the panel that nothing arrived. */
    $this->notArrived = function (): void {
        $row = Refund::query()->orderByDesc('id')->firstOrFail();
        app()->forgetScopedInstances();
        $asked = app(TellPanel::class)->ask($this->ann, $row->id, false, 'Not in the panel today.');
        app(DecideApproval::class)->handle($this->ben, $asked->id, true);
        Pay::commitChecks();
    };
    $this->says = ['BANK-1' => 'cancelled'];
    $this->clock->advance('10 minutes');
    Back::due();
    ($this->go)(1);
    ($this->notArrived)();
    expect(($this->states)())->toBe(['failed', 'approved']);
});

afterEach(function (): void {
    Pay::commitChecks();
});

it('is not sent a second time when the bank has paid the first one meanwhile', function (): void {
    $this->says['BANK-1'] = 'refunded';
    ($this->go)(2);

    expect(($this->sent)())->toBe(1)->and(($this->states)())->toBe(['failed', 'succeeded'])->and(Pay::balances())->toBe([])
        ->and(Refund::query()->where('status', 'succeeded')->sole()->gateway_refund_ref)->toBe('BANK-1')
        ->and(Back::told($this->user))->toContain(MoneyNotices::REFUND_ARRIVED);
});

it('waits and is not sent while the first one is on its way after all, and finance is told once', function (): void {
    $this->says['BANK-1'] = 'processing';
    $before = count(Back::told($this->ann));
    ($this->go)(4);
    expect(($this->sent)())->toBe(1)->and(($this->states)())->toBe(['failed', 'approved'])->and(Back::told($this->ann))->toHaveCount($before + 1);

    $this->says['BANK-1'] = 'refunded';
    ($this->go)(1);
    expect(($this->sent)())->toBe(1)->and(($this->states)())->toBe(['failed', 'succeeded'])->and(Pay::balances())->toBe([]);
});

it('is sent when the first one came to nothing, and ends when the bank pays either of them', function (string $paid): void {
    $this->says['BANK-2'] = 'cancelled';
    ($this->go)(2);
    expect(($this->sent)())->toBe(2)->and(($this->states)())->toBe(['failed', 'initiated'])->and(Pay::balances())->toBe([1100 => 500, 2210 => 500]);

    $this->says[$paid] = 'refunded';
    ($this->go)(1);
    expect(($this->states)())->toBe(['failed', 'succeeded'])->and(Pay::balances())->toBe([])
        ->and(Refund::query()->where('status', 'succeeded')->sole()->gateway_refund_ref)->toBe($paid)
        ->and(array_unique(array_column(Back::differences(), 1)))->not->toContain('open');
})->with(['BANK-1', 'BANK-2']);

it('is not ended by the first one while it is on its way itself: that would hide money that goes twice', function (): void {
    $this->says['BANK-2'] = 'processing';
    ($this->go)(2);
    $this->says['BANK-1'] = 'refunded';
    ($this->go)(1);

    expect(($this->sent)())->toBe(2)->and(($this->states)())->toBe(['failed', 'initiated']);
});

it('is not sent by the button of finance either when an earlier number has been paid', function (): void {
    Pay::set('refunds.retry_count', 1);
    $this->says['BANK-2'] = 'cancelled';
    ($this->go)(2);
    ($this->notArrived)();
    $parked = Refund::query()->where('status', 'approved')->sole();
    $this->says['BANK-1'] = 'refunded';
    app(RetryRefund::class)->again($this->ann, $parked->id);

    expect(($this->sent)())->toBe(2)->and(($this->states)())->toBe(['failed', 'failed', 'succeeded'])->and(Pay::balances())->toBe([]);
});
