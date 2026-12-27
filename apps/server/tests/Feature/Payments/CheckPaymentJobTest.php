<?php

declare(strict_types=1);

use App\Core\Queues\QueueName;
use App\Modules\Payments\Contracts\BankPage;
use App\Modules\Payments\Contracts\GatewayFailed;
use App\Modules\Payments\Gateway\PracticeButton;
use App\Modules\Payments\Jobs\CheckPaymentJob;
use App\Modules\Payments\Models\Payment;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\PayFixtures as Pay;

uses(RefreshDatabase::class);

/*
 * The question to the bank about one payment, and what is done with its answer. WHEN it is asked again is the check plan of group A.
 */

beforeEach(function (): void {
    Pay::boot();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00'));
    $this->id = (string) Pay::start($this->user, $this->booking->id)->paymentId;
    $this->run = fn (?string $id = null): mixed => app()->call([new CheckPaymentJob($id ?? $this->id), 'handle']);
});

it('settles with what the bank says, and a second time changes nothing', function (): void {
    Pay::press($this->id);
    ($this->run)();
    $books = Pay::balances();
    ($this->run)();
    expect(Payment::query()->sole()->status)->toBe('paid')->and($this->booking->refresh()->status)->toBe('confirmed')->and(Pay::balances())->toBe($books);
});

it('leaves everything as it is when the bank does not answer', function (): void {
    Pay::press($this->id, PracticeButton::SaysNothing);
    ($this->run)();
    expect(Payment::query()->sole()->status)->toBe('pending')->and(Pay::basket()[0])->toBe('awaiting_payment');
});

it('asks nobody about a payment that is not there', function (): void {
    ($this->run)((string) Str::uuid7());
    expect(Payment::query()->sole()->status)->toBe('pending');
});

it('asks the company that stands on the payment, also when new payments are off', function (): void {
    Pay::press($this->id);
    Pay::set('payments.enabled', false);
    config(['payments.gateway' => 'off']);
    ($this->run)();
    expect(Payment::query()->sole()->status)->toBe('paid');
});

it('holds no row while it asks', function (): void {
    $depth = null;
    Pay::bank(function () use (&$depth): BankPage {
        $depth = DB::transactionLevel();
        throw new GatewayFailed('no answer');
    }, ask: true);
    ($this->run)();
    expect($depth)->toBe(DB::transactionLevel());
});

it('waits once for each payment, in the queue of payments', function (): void {
    $job = new CheckPaymentJob($this->id);
    expect($job)->toBeInstanceOf(ShouldBeUniqueUntilProcessing::class)->and($job->uniqueId())->toBe($this->id)
        ->and($job->queue)->toBe(QueueName::Payments->value)->and($job->timeout)->toBeLessThan(60);
});
