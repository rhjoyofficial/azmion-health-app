<?php

declare(strict_types=1);

use App\Core\Documents\PdfNotMade;
use App\Core\Notify\Models\Notification;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Payments\Jobs\IssueMissingPapersJob;
use App\Modules\Payments\Models\Invoice;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Support\MoneyNotices;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\PaperFixtures as Papers;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PeopleFixtures;

/*
 * The whole way, with every job and listener real and only the PDF maker a double: PayFixtures::boot() keeps the papers out of all other
 * tests, so a listener that gets lost would be seen nowhere else.
 */

beforeEach(function (): void {
    Pay::boot();
    // Every job runs again at once, as it was before boot() kept some back.
    Queue::swap(Queue::getFacadeRoot()->queue);
    $this->maker = Papers::maker();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00'));
    /** The button "paid" on the page of the practice bank. */
    $this->pay = function (): TestResponse {
        $payment = Pay::start($this->user, $this->booking->id)->paymentId;
        PeopleFixtures::web($this->user);

        return PeopleFixtures::form('post', "/practice-bank/{$payment}", ['button' => 'paid'], "/practice-bank/{$payment}")->assertStatus(303);
    };
    $this->told = fn (): array => Notification::query()->where('user_id', $this->user->id)->where('template_key', 'like', 'money.%')->orderBy('id')->pluck('template_key')->all();
    $this->isBought = fn (): bool => Payment::query()->sole()->status === 'paid' && $this->booking->refresh()->status === BookingStatus::Confirmed->value;
});

afterEach(fn () => Papers::cleanBucket());

it('leads from the press on the bank page to the receipt, its lines, its file and the notice', function (): void {
    ($this->pay)();

    expect(($this->isBought)())->toBeTrue()->and(Papers::papers())->toBe([['RCT-2027-000001', 'receipt', 500, [['consult', 500, 'exempt']]]])
        ->and(Invoice::query()->sole()->pdf_file_id)->not->toBeNull()->and($this->maker->pages)->toHaveCount(1)
        ->and(($this->told)())->toEqualCanonicalizing([MoneyNotices::PAID, MoneyNotices::RECEIPT_READY]);
});

it('leads from a cancelled booking to the credit note, its line and its file', function (): void {
    ($this->pay)();
    MyBookingFixtures::cancel($this->user, $this->booking->id, 10000, 'original_method');

    expect(Refund::query()->sole()->debt_entry_id)->not->toBeNull()
        ->and(Papers::papers())->toBe([['RCT-2027-000001', 'receipt', 500, [['consult', 500, 'exempt']]], ['CRN-2027-000001', 'credit_note', 500, [['back', 500, 'exempt']]]])
        ->and(Invoice::query()->whereNull('pdf_file_id')->count())->toBe(0);
});

it('leaves the payment paid and the notice sent when the paper can not be written', function (): void {
    Exceptions::fake();
    Invoice::creating(static fn () => throw new RuntimeException('no paper today'));

    ($this->pay)();

    expect(($this->isBought)())->toBeTrue()->and(($this->told)())->toBe([MoneyNotices::PAID])->and(Papers::papers())->toBe([])->and(Papers::counters())->toBe([]);
    Exceptions::assertReported(static fn (RuntimeException $e): bool => $e->getMessage() === 'no paper today');

    Invoice::flushEventListeners();
    app()->call([new IssueMissingPapersJob, 'handle']);
    expect(Papers::papers())->toHaveCount(1);
});

it('leaves the payment paid and the notice sent when the PDF maker is away', function (): void {
    Exceptions::fake();
    $this->maker->refusal = PdfNotMade::away('no answer');

    ($this->pay)();

    expect(($this->isBought)())->toBeTrue()->and(($this->told)())->toBe([MoneyNotices::PAID])->and(Papers::papers())->toHaveCount(1)
        ->and(Invoice::query()->sole()->pdf_file_id)->toBeNull();
    Exceptions::assertReported(PdfNotMade::class);
});

it('leaves the payment paid when the queue itself takes no job', function (): void {
    Exceptions::fake();
    Queue::createPayloadUsing(static fn (string $connection, ?string $queue, array $payload): array => str_contains($payload['displayName'], 'IssueMissingPapersJob')
        ? throw new RuntimeException('the queue is down') : []);

    try {
        ($this->pay)();
    } finally {
        Queue::createPayloadUsing(null);
    }

    expect(($this->isBought)())->toBeTrue()->and(($this->told)())->toBe([MoneyNotices::PAID]);
    Exceptions::assertReported(static fn (RuntimeException $e): bool => $e->getMessage() === 'the queue is down');
});
