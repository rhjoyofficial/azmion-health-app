<?php

declare(strict_types=1);

use App\Modules\Payments\Actions\Approvals\DecideApproval;
use App\Modules\Payments\Actions\Checkout\DecideHeldPayment;
use App\Modules\Payments\Actions\Checkout\SettlePayment;
use App\Modules\Payments\Actions\Refunds\RetryRefund;
use App\Modules\Payments\Actions\Refunds\SettleBookingDebts;
use App\Modules\Payments\Actions\Refunds\TellPanel;
use App\Modules\Payments\Contracts\BankState;
use App\Modules\Payments\Contracts\BankTry;
use App\Modules\Payments\Gateway\PracticeButton;
use App\Modules\Payments\Gateway\PracticeRefund;
use App\Modules\Payments\Jobs\RefuseOldHeldPaymentsJob;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Models\MoneyDifference;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Support\TwoPeople;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\RefundFixtures as Back;

uses(RefreshDatabase::class);

/*
 * What the office writes about a payer stands in a row of the money, in every case, and never in the audit log: nothing can take it out
 * of there when the account is deleted (plan-WP-13 decision 48).
 */

const PAYER_WORDS = 'Rahima rang: her card was borrowed by her son.';

beforeEach(function (): void {
    $this->clock = Pay::boot();
    [$this->ann, $this->ben] = [OfficeFixtures::office(['FIN'], 'Ann Office'), OfficeFixtures::office(['FIN'], 'Ben Office')];
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00'));
    /** A held payment of this many taka; $paisa: the bank confirms this much, and the sum is wrong. */
    $this->held = function (int $feeTaka = 500, ?int $paisa = null): Payment {
        DB::table('bookings')->where('id', $this->booking->id)->update(['fee_taka' => $feeTaka]);
        $id = (string) Pay::start($this->user, $this->booking->id, shown: $feeTaka)->paymentId;
        if ($paisa === null) {
            Pay::press($id, PracticeButton::Risky);
            Pay::check($id);
        } else {
            app(SettlePayment::class)->handle($id, [new BankTry(BankState::Valid, 'B-1', 'V-1', $paisa, 'BDT')]);
        }

        return Payment::query()->findOrFail($id);
    };
    $this->answer = function (bool $agrees): void {
        app()->forgetScopedInstances();
        app(DecideApproval::class)->handle($this->ben, MoneyApproval::query()->sole()->id, $agrees);
        Pay::commitChecks();
    };
    /** The audit log and what is written about these, as text. */
    $this->log = fn (): string => (string) DB::table('audit_logs')->selectRaw("string_agg(row_to_json(audit_logs)::text, ' ') AS line")->value('line');
});

afterEach(fn () => expect(($this->log)())->not->toContain('Rahima rang')->not->toContain('borrowed'));

it('stands on the payment when one person decided', function (string $what): void {
    $payment = ($this->held)();
    app(DecideHeldPayment::class)->{$what}($this->ann, $payment->id, PAYER_WORDS);
    Pay::commitChecks();
    $line = DB::table('audit_logs')->where('action', $what === 'release' ? 'payment.release_decided' : 'payment.refuse_decided')->sole();

    expect($payment->refresh()->hold_note)->toBe(PAYER_WORDS)->and($payment->status)->toBe('paid')->and($line->reason)->toBeNull()
        ->and(MoneyDifference::query()->count())->toBe(0);
})->with(['release', 'refuse']);

it('stands on the payment and on the difference when the sum was wrong', function (): void {
    $payment = ($this->held)(paisa: 49900);
    app(DecideHeldPayment::class)->refuse($this->ann, $payment->id, PAYER_WORDS);

    expect($payment->refresh()->hold_note)->toBe(PAYER_WORDS)->and(MoneyDifference::query()->sole()->note)->toBe(PAYER_WORDS);
});

it('stands on the request and on the payment when two decided, and only on the request after a no', function (bool $agrees): void {
    $payment = ($this->held)(3000);
    app(DecideHeldPayment::class)->release($this->ann, $payment->id, PAYER_WORDS);
    ($this->answer)($agrees);

    expect(MoneyApproval::query()->sole()->reason)->toBe(PAYER_WORDS)->and($payment->refresh()->hold_note)->toBe($agrees ? PAYER_WORDS : null)
        ->and(DB::table('audit_logs')->where('action', 'money_approval.asked')->sole()->reason)->toBeNull();
})->with(['yes' => true, 'no' => false]);

it('stands nowhere when the clock decided', function (): void {
    $payment = ($this->held)();
    $this->clock->advance('25 hours');
    app()->forgetScopedInstances();
    app()->call([new RefuseOldHeldPaymentsJob, 'handle']);

    expect($payment->refresh()->status)->toBe('paid')->and($payment->hold_note)->toBeNull();
});

describe('about a refund', function (): void {
    beforeEach(function (): void {
        Pay::paid($this->user, $this->booking->id);
        MyBookingFixtures::cancel($this->user, $this->booking->id, 10000, 'original_method');
        app(SettleBookingDebts::class)->handle($this->booking->id);
        $this->refund = Refund::query()->sole();
        $this->clock->advance('10 minutes');
    });

    it('how the patient said yes to the wallet stands on the new refund, and what stood on the old one stays there', function (): void {
        DB::table('refunds')->where('id', $this->refund->id)->update(['rule_snapshot' => json_encode([...$this->refund->rule_snapshot, 'note' => 'The words of the first time'])]);
        Pay::set('refunds.retry_count', 1);
        Back::play(PracticeRefund::Refused);
        Back::send($this->refund->id);
        $parked = Refund::query()->where('status', 'approved')->sole();
        $new = app(RetryRefund::class)->intoWallet($this->ann, $parked->id, PAYER_WORDS);

        expect($new->refresh()->rule_snapshot)->toEqual([...$parked->rule_snapshot, 'note' => PAYER_WORDS])->and($new->status)->toBe('succeeded')
            ->and($parked->refresh()->rule_snapshot['note'])->toBe('The words of the first time')
            ->and(DB::table('audit_logs')->where('action', 'refund.into_wallet')->sole()->reason)->toBeNull();
    });

    it('what the panel of the bank says stands on the request and on the difference', function (bool $arrived): void {
        Back::play(PracticeRefund::Cancelled);
        Back::send($this->refund->id);
        $this->clock->advance('6 hours');
        Back::ask($this->refund->id);
        app()->forgetScopedInstances();
        app(TellPanel::class)->ask($this->ann, $this->refund->id, $arrived, PAYER_WORDS);
        ($this->answer)(true);

        expect(MoneyApproval::query()->sole()->reason)->toBe(PAYER_WORDS)->and(MoneyDifference::query()->sole()->note)->toBe(PAYER_WORDS)
            ->and($this->refund->refresh()->status)->toBe($arrived ? 'succeeded' : 'failed')
            ->and(DB::table('audit_logs')->where('subject_id', $this->refund->id)->whereNotNull('reason')->count())->toBe(0);
    })->with(['it arrived' => true, 'it did not' => false]);
});

it('keeps why a limit of the office was changed: no payer is named there', function (): void {
    app(TwoPeople::class)->ask('setting_value', (string) Str::uuid7(), 0, OfficeFixtures::office(['ADM'], 'Ada Office'), 'The board decided it on Monday.', payload: ['key' => 'x', 'value' => 1]);

    expect(DB::table('audit_logs')->where('action', 'money_approval.asked')->sole()->reason)->toBe('The board decided it on Monday.');
});
