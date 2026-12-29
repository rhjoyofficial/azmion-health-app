<?php

declare(strict_types=1);

use App\Core\Queues\QueueName;
use App\Modules\Payments\Actions\Papers\MissingPapers;
use App\Modules\Payments\Actions\Refunds\OpenRefund;
use App\Modules\Payments\Actions\Refunds\SettleBookingDebts;
use App\Modules\Payments\Events\CheckoutPaid;
use App\Modules\Payments\Events\RefundDecided;
use App\Modules\Payments\Jobs\IssueMissingPapersJob;
use App\Modules\Payments\Listeners\MakePapers;
use App\Modules\Payments\Models\Invoice;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Support\TranId;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\IndexPlan;
use Tests\Support\MyBookingFixtures;
use Tests\Support\PaperFixtures as Papers;
use Tests\Support\PayFixtures as Pay;

/* Papers come from an event; what a dead worker left is found every five minutes (plan-WP-13 decision 34, Q12). */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    Queue::fake();
    $this->sweep = fn () => app()->call([new IssueMissingPapersJob, 'handle']);
});

it('starts one job for the basket and one for the refund, on the queue of slow work', function (): void {
    app(MakePapers::class)->paid(new CheckoutPaid('the basket'));
    app(MakePapers::class)->decided(new RefundDecided('the refund'));

    Queue::assertPushed(IssueMissingPapersJob::class, 2);
    Queue::assertPushedOn(QueueName::Maintenance->value, IssueMissingPapersJob::class, static fn (IssueMissingPapersJob $job): bool => $job->checkoutId === 'the basket' && $job->refundId === null);
    Queue::assertPushedOn(QueueName::Maintenance->value, IssueMissingPapersJob::class, static fn (IssueMissingPapersJob $job): bool => $job->checkoutId === null && $job->refundId === 'the refund');
});

it('writes the paper of its basket, and the one of its refund', function (): void {
    [$user, $person] = BookingFixtures::patient();
    $booking = Pay::booked($user, $person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00'));
    $basketId = Pay::paid($user, $booking->id)->checkout_id;
    Papers::bought();

    app()->call([new IssueMissingPapersJob(checkoutId: $basketId), 'handle']);
    expect(array_column(Papers::papers(), 1))->toBe(['receipt']);

    MyBookingFixtures::cancel($user, $booking->id, 10000, 'original_method');
    app(SettleBookingDebts::class)->handle($booking->id);
    app()->call([new IssueMissingPapersJob(refundId: Refund::query()->sole()->id), 'handle']);
    expect(array_column(Papers::papers(), 1))->toBe(['receipt', 'credit_note']);
});

it('finds every basket and refund whose paper was never made, once', function (): void {
    [$user, $person] = BookingFixtures::patient();
    $booking = Pay::booked($user, $person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00'));
    Pay::paid($user, $booking->id);
    MyBookingFixtures::cancel($user, $booking->id, 10000, 'original_method');
    app(SettleBookingDebts::class)->handle($booking->id);
    Papers::bought(300, 300);

    ($this->sweep)();
    ($this->sweep)();

    expect(array_column(Papers::papers(), 0))->toBe(['RCT-2027-000001', 'RCT-2027-000002', 'CRN-2027-000001'])
        ->and(app(MissingPapers::class)->baskets())->toBe([])->and(app(MissingPapers::class)->refunds())->toBe([]);
});

it('writes one credit note for money that is tried again or takes another way, by the event of every row and by the sweep', function (bool $failedFirst, bool $intoWallet): void {
    [$user, $person] = BookingFixtures::patient();
    $booking = Pay::booked($user, $person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00'));
    Pay::paid($user, $booking->id);
    MyBookingFixtures::cancel($user, $booking->id, 10000, 'original_method');
    app(SettleBookingDebts::class)->handle($booking->id);
    $first = Refund::query()->sole();
    if ($failedFirst) {
        $first->forceFill(['status' => 'initiated', 'gateway_refund_no' => TranId::next('R')])->save();
        $first->forceFill(['status' => 'failed', 'to_send_taka' => 0])->save();
    }
    $next = DB::transaction(fn (): Refund => app(OpenRefund::class)->follow($first, $intoWallet));

    ($this->sweep)();
    expect($next->retry_of_id)->toBe($first->id)->and(app(MissingPapers::class)->refunds())->toBe([]);
    foreach ([$first->id, $next->id, $next->id] as $refundId) {
        app()->call([new IssueMissingPapersJob(refundId: $refundId), 'handle']);
    }

    expect(Papers::papers())->toBe([['RCT-2027-000001', 'receipt', 500, [['consult', 500, 'exempt']]], ['CRN-2027-000001', 'credit_note', 500, [['back', 500, 'exempt']]]])
        ->and(Invoice::query()->where('kind', 'credit_note')->sole()->refund_id)->toBe($first->id);
})->with(['the bank said no, and we try again' => [true, false], 'the bank said no, then the wallet' => [true, true], 'the wallet instead' => [false, true]]);

it('goes on behind a basket that no paper can be made of', function (): void {
    Exceptions::fake();
    $wrong = Papers::bought(500, 0, [['doctor_service', 499, 'exempt']]);
    Papers::bought();

    ($this->sweep)();

    expect(array_column(Papers::papers(), 0))->toBe(['RCT-2027-000001'])->and(app(MissingPapers::class)->baskets())->toBe([$wrong->id]);
    Exceptions::assertReported(LogicException::class);
});

it('writes a basket that no paper can be made of down once, not every five minutes', function (): void {
    Exceptions::fake();
    Papers::bought(500, 0, [['doctor_service', 499, 'exempt']]);

    foreach (range(1, 3) as $ignored) {
        ($this->sweep)();
    }

    Exceptions::assertReportedCount(1);
});

it('takes the next ones behind the last, so the front never holds back the rest', function (): void {
    $ids = [Papers::bought()->id, Papers::bought()->id, Papers::bought()->id];
    sort($ids);
    $missing = app(MissingPapers::class);

    expect($missing->baskets(2))->toBe([$ids[0], $ids[1]])->and($missing->baskets(2, $ids[1]))->toBe([$ids[2]]);
});

it('finds a refund by the day it was decided, however long ago it was asked for', function (): void {
    $basket = Papers::bought();
    $refund = Papers::back($basket->id, 500, ['id' => (string) Str::uuid7(now()->subDays(300))]);

    expect(app(MissingPapers::class)->refunds())->toBe([$refund->id]);
    ($this->sweep)();

    expect(array_column(Papers::papers(), 1))->toBe(['receipt', 'credit_note'])->and(app(MissingPapers::class)->refunds())->toBe([]);
});

it('loses no refund at the edge of a page, also when one decision stands behind several', function (): void {
    $first = Papers::back(Papers::bought()->id);
    $ofOneDecision = [Papers::back(Papers::bought()->id, 500, ['debt_entry_id' => $first->debt_entry_id])->id, $first->id];
    sort($ofOneDecision);
    $later = Papers::back(Papers::bought()->id, 500, ['id' => (string) Str::uuid7(now()->subDays(300))]);
    $missing = app(MissingPapers::class);

    expect($missing->refunds(1))->toBe([$ofOneDecision[0]])->and($missing->refunds(1, $ofOneDecision[0]))->toBe([$ofOneDecision[1]])
        ->and($missing->refunds(1, $ofOneDecision[1]))->toBe([$later->id])->and($missing->refunds(1, $later->id))->toBe([]);
});

it('looks at the baskets by their key and at the refunds by their decision, and reads no table whole', function (): void {
    $plans = [];
    DB::listen(function ($query) use (&$plans): void {
        $plans[] = [$query->sql, $query->bindings];
    });
    app(MissingPapers::class)->baskets();
    app(MissingPapers::class)->refunds();
    [$baskets, $refunds] = array_map(static fn (array $one): string => IndexPlan::of(...$one), array_slice($plans, 0, 2));

    // The key stands in two indexes of baskets; what counts is that the id is the range.
    expect($baskets)->toContain('Index Cond: (id > ')->not->toContain('Seq Scan')
        ->and($refunds)->toContain('refunds_debt_entry_id_index')->toContain('Index Cond: (debt_entry_id >')->not->toContain('Seq Scan');
});
