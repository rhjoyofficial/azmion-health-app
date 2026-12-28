<?php

declare(strict_types=1);

use App\Modules\Payments\Actions\Papers\IssuePaper;
use App\Modules\Payments\Actions\Papers\MissingPapers;
use App\Modules\Payments\Actions\Refunds\OpenRefund;
use App\Modules\Payments\Actions\Refunds\SettleBookingDebts;
use App\Modules\Payments\Enums\PaperKind;
use App\Modules\Payments\Gateway\PracticeButton;
use App\Modules\Payments\Jobs\RenderPaperJob;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\CheckoutLine;
use App\Modules\Payments\Models\Invoice;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Support\PaperNumbers;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\PaperFixtures as Papers;
use Tests\Support\PayFixtures as Pay;

/* Receipts, invoices and credit notes (plan-WP-13 decision 34): one paper for one thing, numbers without gaps, lines that add up. */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    Queue::fake();
    $this->issue = app(IssuePaper::class);
    /** A booking of its own, that may be paid. */
    $this->booking = function (int $day = 17): array {
        [$user, $person] = BookingFixtures::patient();

        return [$user, Pay::booked($user, $person->id, BookingFixtures::slot(CalendarFixtures::doctor(), "2027-01-{$day} 09:00"))];
    };
});

it('gives a paid consult one receipt, with the first number of the year', function (): void {
    [$user, $booking] = ($this->booking)();
    $payment = Pay::paid($user, $booking->id);

    $papers = $this->issue->ofBasket($payment->checkout_id);

    expect(Papers::papers())->toBe([['RCT-2027-000001', 'receipt', 500, [['consult', 500, 'exempt']]]])
        ->and($papers)->toHaveCount(1)
        ->and($papers[0]->refresh()->only(['checkout_id', 'payment_id', 'refund_id', 'person_id', 'pdf_file_id']))->toBe(['checkout_id' => $payment->checkout_id,
            'payment_id' => $payment->id, 'refund_id' => null, 'person_id' => $booking->person_id, 'pdf_file_id' => null])
        ->and($papers[0]->issued_at->equalTo($this->clock->now()))->toBeTrue()
        ->and(Papers::counters())->toBe(['receipt 2027' => 1]);
    Queue::assertPushed(RenderPaperJob::class, static fn (RenderPaperJob $job): bool => $job->paperId === $papers[0]->id);
});

it('says with one line in the audit log which paper was made', function (): void {
    [$user, $booking] = ($this->booking)();
    $paper = $this->issue->ofBasket(Pay::paid($user, $booking->id)->checkout_id)[0];

    $row = DB::table('audit_logs')->where('action', 'paper.issued')->sole();
    expect($row->subject_id)->toBe($paper->id)->and(json_decode((string) $row->after, true))->toBe(['kind' => 'receipt', 'total_taka' => 500]);
});

it('makes nothing new when it is asked again', function (): void {
    [$user, $booking] = ($this->booking)();
    $payment = Pay::paid($user, $booking->id);
    $first = $this->issue->ofBasket($payment->checkout_id)[0]->id;

    expect($this->issue->ofBasket($payment->checkout_id)[0]->id)->toBe($first)->and(Papers::papers())->toHaveCount(1)->and(Papers::counters())->toBe(['receipt 2027' => 1]);
    Queue::assertPushed(RenderPaperJob::class, 1);
});

it('names what was bought; the wallet is a way to pay, not a line', function (): void {
    [$user, $booking] = ($this->booking)();
    Pay::wallet($user->id, 120);
    $this->issue->ofBasket(Pay::paid($user, $booking->id, true, 380)->checkout_id);

    expect(Papers::papers())->toBe([['RCT-2027-000001', 'receipt', 500, [['consult', 500, 'exempt']]]]);
});

it('gives a basket that the wallet paid alone one receipt too', function (): void {
    [$user, $booking] = ($this->booking)();
    Pay::wallet($user->id, 500);
    Pay::start($user, $booking->id, true, 0);
    $basket = Checkout::query()->sole();

    $this->issue->ofBasket($basket->id);
    $this->issue->ofBasket($basket->id);

    expect(Papers::papers())->toHaveCount(1)->and(Invoice::query()->sole()->only(['payment_id', 'total_taka']))->toBe(['payment_id' => null, 'total_taka' => 500]);
});

it('lists the service charge and the dues of before on lines of their own, each with its VAT class', function (): void {
    $basket = Papers::bought(700, 0, [['doctor_service', 400, 'exempt'], ['platform_fee', 100, 'taxable'], ['due', 200, 'none']],
        ['subtotal_taka' => 500, 'dues_added_taka' => 200]);

    $this->issue->ofBasket($basket->id);

    expect(Papers::papers())->toBe([['RCT-2027-000001', 'receipt', 700, [['consult', 400, 'exempt'], ['service_charge', 100, 'taxable'], ['due', 200, 'none']]]]);
});

it('makes no paper when the lines do not add up, and the number is not lost', function (array $lines, string $why): void {
    $wrong = Papers::bought(500, 0, $lines);

    expect(fn () => $this->issue->ofBasket($wrong->id))->toThrow(LogicException::class, $why)
        ->and(Papers::papers())->toBe([])->and(Papers::counters())->toBe([]);
    Queue::assertNotPushed(RenderPaperJob::class);

    $this->issue->ofBasket(Papers::bought()->id);
    expect(Papers::papers()[0][0])->toBe('RCT-2027-000001');
})->with([
    'too little' => [[['doctor_service', 450, 'exempt']], 'add up to 450 taka, not to 500'],
    'too much' => [[['doctor_service', 500, 'exempt'], ['platform_fee', 1, 'taxable']], 'add up to 501 taka, not to 500'],
    'no lines' => [[], 'add up to 0 taka, not to 500'],
    'a line without words' => [[['doctor_service', 600, 'exempt'], ['coupon_discount', -100, 'none']], 'no words for a line of the kind coupon_discount'],
]);

it('makes no paper about a basket that nobody paid', function (): void {
    $open = Checkout::factory()->create();
    CheckoutLine::factory()->create(['checkout_id' => $open->id]);
    $free = Checkout::factory()->create(['status' => 'free', 'subtotal_taka' => 0, 'total_taka' => 0]);
    // The database allows a sum on a basket that is not bought; the state decides, not the sum.
    $notBought = Checkout::factory()->create(['subtotal_taka' => 500, 'total_taka' => 500, 'money_paid_taka' => 500]);
    CheckoutLine::factory()->create(['checkout_id' => $notBought->id, 'kind' => 'doctor_service', 'amount_taka' => 500]);

    expect($this->issue->ofBasket($open->id))->toBe([])->and($this->issue->ofBasket($free->id))->toBe([])->and($this->issue->ofBasket($notBought->id))->toBe([])->and(Papers::papers())->toBe([])->and(Papers::counters())->toBe([]);
});

it('gives money that bought nothing no paper, neither when it came nor when it goes back', function (): void {
    [$user, $booking] = ($this->booking)();
    $first = (string) Pay::start($user, $booking->id)->paymentId;
    Pay::press($first, PracticeButton::Failed);
    Pay::check($first);
    $second = Pay::paid($user, $booking->id);
    // The bank says later that the first one was paid as well.
    Pay::press($first);
    Pay::check($first);
    $refund = Refund::query()->sole();

    $this->issue->ofBasket($second->checkout_id);

    expect($refund->reason_code)->toBe('paid_twice')->and($this->issue->ofRefund($refund->id))->toBeNull()
        ->and(app(MissingPapers::class)->refunds())->toBe([])->and(Papers::papers())->toBe([['RCT-2027-000001', 'receipt', 500, [['consult', 500, 'exempt']]]])->and(Invoice::query()->sole()->payment_id)->toBe($second->id);
});

it('gives a refund one credit note with a series of its own', function (): void {
    [$user, $booking] = ($this->booking)();
    $payment = Pay::paid($user, $booking->id);
    $this->issue->ofBasket($payment->checkout_id);
    MyBookingFixtures::cancel($user, $booking->id, 10000, 'original_method');
    app(SettleBookingDebts::class)->handle($booking->id);
    $refund = Refund::query()->sole();

    $note = $this->issue->ofRefund($refund->id);
    $again = $this->issue->ofRefund($refund->id);

    expect(Papers::papers())->toBe([['RCT-2027-000001', 'receipt', 500, [['consult', 500, 'exempt']]], ['CRN-2027-000001', 'credit_note', 500, [['back', 500, 'exempt']]]])
        ->and($again?->id)->toBe($note?->id)->and($note?->only(['refund_id', 'payment_id', 'checkout_id']))
        ->toBe(['refund_id' => $refund->id, 'payment_id' => $payment->id, 'checkout_id' => $payment->checkout_id])
        ->and(Papers::counters())->toBe(['credit_note 2027' => 1, 'receipt 2027' => 1]);
});

it('writes the receipt first when the money goes back before it was made', function (): void {
    [$user, $booking] = ($this->booking)();
    Pay::paid($user, $booking->id);
    MyBookingFixtures::cancel($user, $booking->id, 10000, 'original_method');
    app(SettleBookingDebts::class)->handle($booking->id);

    $this->issue->ofRefund(Refund::query()->sole()->id);

    expect(array_column(Papers::papers(), 0))->toBe(['RCT-2027-000001', 'CRN-2027-000001']);
});

it('makes one credit note over the whole sum when the money goes into the wallet instead', function (): void {
    [$user, $booking] = ($this->booking)();
    Pay::paid($user, $booking->id);
    MyBookingFixtures::cancel($user, $booking->id, 10000, 'original_method');
    app(SettleBookingDebts::class)->handle($booking->id);
    $first = Refund::query()->sole();
    $next = DB::transaction(fn (): Refund => app(OpenRefund::class)->follow($first, true));

    $note = $this->issue->ofRefund($next->id);

    expect([$first->refresh()->status, $next->status, $next->retry_of_id])->toBe(['rejected', 'succeeded', $first->id])
        ->and($note?->refund_id)->toBe($first->id)->and($this->issue->ofRefund($first->id)?->id)->toBe($note?->id)
        ->and(Papers::papers())->toBe([['RCT-2027-000001', 'receipt', 500, [['consult', 500, 'exempt']]], ['CRN-2027-000001', 'credit_note', 500, [['back', 500, 'exempt']]]]);
});

it('makes no credit note about money that a second person has not agreed to, or refused', function (string $status): void {
    $payment = Payment::query()->where('checkout_id', Papers::bought()->id)->sole();
    $asked = Refund::factory()->walkedTo($status)->create(['checkout_id' => $payment->checkout_id, 'payment_id' => $payment->id]);

    expect($asked->status)->toBe($status)->and($this->issue->ofRefund($asked->id))->toBeNull()->and(Papers::papers())->toBe([]);
})->with(['requested', 'rejected']);

it('counts by the year of Dhaka', function (): void {
    [$old, $new] = [Papers::bought(), Papers::bought()];
    $this->clock->set('2026-12-31 17:59:59');
    $this->issue->ofBasket($old->id);
    $this->clock->set('2026-12-31 18:00:00');
    $this->issue->ofBasket($new->id);

    expect(array_column(Papers::papers(), 0))->toBe(['RCT-2026-000001', 'RCT-2027-000001'])->and(Papers::counters())->toBe(['receipt 2026' => 1, 'receipt 2027' => 1]);
});

it('goes on after 999,999 with a longer number', function (): void {
    DB::table('invoice_number_counters')->insert(['kind' => 'receipt', 'year' => 2027, 'last_no' => 999_999]);

    expect($this->issue->ofBasket(Papers::bought()->id)[0]->number)->toBe('RCT-2027-1000000');
});

it('gives no number outside of a transaction, where it could not go back', function (): void {
    DB::shouldReceive('transactionLevel')->andReturn(0);
    app(PaperNumbers::class)->next(PaperKind::Receipt, $this->clock->now());
})->throws(LogicException::class, 'a number of a paper needs the transaction of its paper');

it('adds an invoice for the purposes of the setting, with the same lines, once', function (): void {
    Pay::set('documents.invoice_purposes', ['package', 'booking']);
    $byCard = Papers::bought();
    $byWallet = Papers::bought(300, 300);

    foreach ([$byCard, $byWallet, $byCard, $byWallet] as $basket) {
        expect($this->issue->ofBasket($basket->id))->toHaveCount(2);
    }

    expect(Papers::papers())->toBe([
        ['RCT-2027-000001', 'receipt', 500, [['consult', 500, 'exempt']]], ['INV-2027-000001', 'invoice', 500, [['consult', 500, 'exempt']]],
        ['RCT-2027-000002', 'receipt', 300, [['consult', 300, 'exempt']]], ['INV-2027-000002', 'invoice', 300, [['consult', 300, 'exempt']]],
    ]);
});
