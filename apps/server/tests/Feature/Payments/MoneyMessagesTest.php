<?php

declare(strict_types=1);

use App\Core\Notify\AskAgain;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Models\Notification;
use App\Core\Notify\NoticeRules;
use App\Core\Notify\NotificationLink;
use App\Core\Notify\SmsByNotice;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Support\MoneyNotices;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\ErasureFixtures;
use Tests\Support\FakeSmsGateway;
use Tests\Support\MessageFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PeopleFixtures;

/*
 * The notices about money on the way of plan-WP-15: each event is told once (decision 3), an SMS goes only when the office switched it on,
 * with neutral words, to the login that paid (decisions 8 and 10), and it is asked again when it leaves (decisions 9 and 13).
 * plan-WP-13 decision 49 stays: in the app alone until somebody switches it on.
 */

/** Paid, decided, given back, needs you: the row of the plan. */
const MONEY_NEWS = [
    MoneyNotices::PAID, MoneyNotices::CHECKING, MoneyNotices::REFUND_ON_ITS_WAY, MoneyNotices::REFUND_ARRIVED, MoneyNotices::REFUND_IN_WALLET,
    MoneyNotices::REFUND_DELAYED, MoneyNotices::REQUEST_ANSWERED, MoneyNotices::WRONG_SUM,
];

/** In the app alone, whatever the setting says: a second SMS for one payment, and news for the desk of finance. */
const MONEY_IN_THE_APP = [
    MoneyNotices::RECEIPT_READY,
    MoneyNotices::PAYOUT_SENT, MoneyNotices::PAYOUT_PAID, MoneyNotices::PAYOUT_REFUSED, MoneyNotices::PAYOUT_BACK, MoneyNotices::WALLET_CHANGED,
    MoneyNotices::DUE_ADDED, MoneyNotices::DUE_PAID, MoneyNotices::DUE_WAIVED,
    MoneyNotices::FOR_FINANCE_HELD, MoneyNotices::FOR_FINANCE_DIFFERENCE, MoneyNotices::FOR_FINANCE_REQUEST, MoneyNotices::FOR_FINANCE_REFUND_STUCK, MoneyNotices::FOR_FINANCE_BATCH_DUE,
];

/** To a doctor, in the app alone: the page of their earnings has the rest (plan-WP-13 decision 49). */
const MONEY_OF_A_DOCTOR = [
    MoneyNotices::EARNINGS_READY, MoneyNotices::WITHDRAWAL_APPROVED, MoneyNotices::WITHDRAWAL_REFUSED, MoneyNotices::WITHDRAWAL_PAID, MoneyNotices::WITHDRAWAL_FAILED,
];

/** By SMS in any case, whatever the setting says: a doctor who has left opens no page any more. */
const MONEY_AFTER_LEAVING = [MoneyNotices::LAST_PAYOUT_AGREED, MoneyNotices::LAST_PAYOUT_PAID, MoneyNotices::LAST_PAYOUT_FAILED];

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    BookingFixtures::shop();
    Pay::books();
    $this->sms = FakeSmsGateway::bind();
    [$this->payer, $this->person] = BookingFixtures::signedUp();
    $this->basket = Checkout::factory()->create(['person_id' => $this->person->id, 'payer_user_id' => $this->payer->id])->id;
    $this->switchOn = fn () => MessageFixtures::setting(SmsByNotice::KEY, ['payment' => true]);
});

function moneyTold(string $basketId, string $key, string $event = 'e1'): void
{
    app(MoneyNotices::class)->payer($basketId, $key, $event);
}

/** @return list<string> "circle status reason" of every SMS and mail */
function moneyRows(): array
{
    return MessageLog::query()->orderBy('id')->get()->map(fn (MessageLog $row): string => trim("{$row->circle} {$row->status} {$row->reason}"))->all();
}

it('has a decision about the SMS for every notice there is', function (): void {
    expect(array_values((new ReflectionClass(MoneyNotices::class))->getConstants()))->toEqualCanonicalizing([...MONEY_NEWS, ...MONEY_IN_THE_APP, ...MONEY_OF_A_DOCTOR, ...MONEY_AFTER_LEAVING]);
    foreach (MONEY_NEWS as $key) {
        expect(NoticeRules::of($key))->switch->toBe('payment')->words->toBe(NoticeRules::PAYMENT_WORDS);
    }
    foreach ([...MONEY_IN_THE_APP, ...MONEY_OF_A_DOCTOR] as $key) {
        expect(NoticeRules::of($key))->toBeNull($key);
    }
    foreach (MONEY_AFTER_LEAVING as $key) {
        expect(NoticeRules::of($key))->not->toBeNull($key)->switch->toBeNull($key);
    }
});

it('sends no SMS about money until the office switches it on', function (): void {
    foreach (MONEY_NEWS as $key) {
        moneyTold($this->basket, $key);
    }

    expect(Notification::query()->where('user_id', $this->payer->id)->count())->toBe(count(MONEY_NEWS))->and(moneyRows())->toBe([]);
});

it('texts the login that paid, and says only that there is news', function (string $key): void {
    ($this->switchOn)();
    moneyTold($this->basket, $key);

    expect(MessageLog::query()->sole())->circle->toBe('payer')->status->toBe('sent')->user_id->toBe($this->payer->id)->person_id->toBeNull()
        ->about_type->toBe('checkout')->about_id->toBe($this->basket)
        ->and($this->sms->handed)->toHaveCount(1)
        ->and($this->sms->handed[0]->body)->toMatch('/there is news about a payment|একটি পেমেন্টের খবর আছে/u')->not->toMatch('/[0-9০-৯]/u');
})->with(MONEY_NEWS);

it('writes no SMS for the receipt, for the wallet and for finance, also when it is switched on', function (): void {
    ($this->switchOn)();
    $finance = OfficeFixtures::office(['FIN'], 'Ann Office');
    moneyTold($this->basket, MoneyNotices::RECEIPT_READY);
    $forFinance = array_filter(MONEY_IN_THE_APP, static fn (string $key): bool => str_starts_with($key, 'money.finance_'));
    foreach (array_slice(MONEY_IN_THE_APP, 1) as $key) {
        in_array($key, $forFinance, true) ? app(MoneyNotices::class)->finance('payments.ledger.read', $key, new NotificationLink('payment', (string) Str::uuid7()))
            : app(MoneyNotices::class)->wallet($this->payer->id, $key, (string) Str::uuid7());
    }

    expect(Notification::query()->where('user_id', $finance->id)->count())->toBe(count($forFinance))
        ->and(Notification::query()->where('user_id', $this->payer->id)->count())->toBe(count(MONEY_IN_THE_APP) - count($forFinance))->and(moneyRows())->toBe([]);
});

it('tells one event once, however often it is told, and the next event again', function (): void {
    ($this->switchOn)();
    $finance = OfficeFixtures::office(['FIN'], 'Ann Office');
    $link = new NotificationLink('payment', (string) Str::uuid7());
    foreach (['refund 1', 'refund 1', 'refund 2'] as $event) {
        moneyTold($this->basket, MoneyNotices::REFUND_ON_ITS_WAY, $event);
        app(MoneyNotices::class)->finance('payments.ledger.read', MoneyNotices::FOR_FINANCE_REFUND_STUCK, $link, $event);
    }

    expect(Notification::query()->where('user_id', $this->payer->id)->count())->toBe(2)->and($this->sms->handed)->toHaveCount(2)
        ->and(Notification::query()->where('user_id', $finance->id)->count())->toBe(2);
});

it('has an answer for "is it still true"', function (): void {
    expect(app(AskAgain::class)->answersFor('checkout'))->toBeTrue();
});

it('does not say that we are checking a payment that is paid when the SMS leaves', function (): void {
    ($this->switchOn)();
    $booking = Pay::booked($this->payer, $this->person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00'));
    $started = Pay::start($this->payer, $booking->id);
    $basket = (string) DB::table('payments')->where('id', $started->paymentId)->value('checkout_id');
    Queue::fakeFor(function () use ($basket): void {
        moneyTold($basket, MoneyNotices::CHECKING);
        moneyTold($basket, MoneyNotices::PAID);
        moneyTold($basket, MoneyNotices::WRONG_SUM);
    });
    Pay::press((string) $started->paymentId);
    Queue::fakeFor(fn () => Pay::check((string) $started->paymentId));

    $end = function (string $key): string {
        $id = MessageLog::query()->where('template_key', $key)->orderBy('id')->firstOrFail()->id;
        MessageFixtures::send($id);

        return trim(MessageFixtures::row($id)->status.' '.MessageFixtures::row($id)->reason);
    };
    expect($end(MoneyNotices::CHECKING))->toBe('skipped not_true_any_more')->and($end(MoneyNotices::PAID))->toBe('sent')
        // That money still goes back, whatever was paid since.
        ->and($end(MoneyNotices::WRONG_SUM))->toBe('sent');
});

it('stays with the payer when the person it was paid for is deleted, and goes with the payer', function (): void {
    DeletionFixtures::everythingIsBuilt();
    ($this->switchOn)();
    $child = PeopleFixtures::dependant(PeopleFixtures::group($this->person));
    $basket = Checkout::factory()->create(['person_id' => $child->id, 'payer_user_id' => $this->payer->id])->id;
    moneyTold($basket, MoneyNotices::PAID);
    $notice = Notification::query()->where('template_key', MoneyNotices::PAID)->sole()->id;

    ErasureFixtures::run(ErasureFixtures::due($this->clock, $child, $this->payer));

    expect(Notification::query()->whereKey($notice)->exists())->toBeTrue()
        ->and(MessageLog::query()->where('template_key', MoneyNotices::PAID)->sole())->user_id->toBe($this->payer->id)->about_id->toBe($basket);

    ErasureFixtures::run(ErasureFixtures::due($this->clock, $this->person));

    expect(Notification::query()->whereKey($notice)->exists())->toBeFalse()
        ->and(MessageLog::query()->where('template_key', MoneyNotices::PAID)->sole())->user_id->toBeNull()->about_id->toBeNull()->body_enc->toBeNull();
});
