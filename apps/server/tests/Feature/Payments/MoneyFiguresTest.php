<?php

declare(strict_types=1);

use App\Core\Ledger\Book;
use App\Core\Ledger\ChartOfAccounts;
use App\Core\Ledger\EntryKind;
use App\Core\Ledger\JournalLine;
use App\Core\Ledger\LedgerPoster;
use App\Core\Reports\Span;
use App\Core\Time\TestClock;
use App\Modules\Payments\Actions\Refunds\SettleBookingDebts;
use App\Modules\Payments\Contracts\DiscountParts;
use App\Modules\Payments\Contracts\MoneyFigures;
use App\Modules\Payments\Contracts\MoneySums;
use App\Modules\Payments\Support\ConsultShare;
use App\Modules\Payments\Support\MoneyBack;
use App\Modules\Payments\Support\Postings;
use App\Modules\Payments\Support\Purse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Core\Ledger\LedgerFixtures as F;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\PayFixtures as Pay;

uses(RefreshDatabase::class);

/*
 * The one reader of the books for reports (plan-WP-24 decision 3): never one word "revenue" but what patients paid, what went back, the part
 * of the doctors, of the partners and ours. Every expected number here is written by hand from the table of plan-WP-13 decision 17: fee 500,
 * our share 100, the doctor's 400. And for every day: paid + newly owed = back + doctors + partners + ours.
 */

const WP24A_PATIENT = '01a26990-0000-7000-8000-000000000001';
const WP24A_DOCTOR = '01a26990-0000-7000-8000-00000000000a';
const WP24A_OTHER = '01a26990-0000-7000-8000-00000000000b';
const WP24A_PARTNER = '01a26990-0000-7000-8000-0000000000f1';
const WP24A_CARD = '1100-gateway-clearing';

/** Books in which nothing runs dry, filled a month before the days that are counted. */
function wp24a_books(): TestClock
{
    $clock = TestClock::install('2026-12-10 06:00:00');
    F::seedChart();
    $owed = [F::account('2200-patient-wallet', 'patient'), F::account('2220-patient-wallet-held', 'patient'), F::account('2210-refunds-owed'),
        F::account('2100-doctor-payable-pending', 'doctorA'), F::account('2110-doctor-payable-available', 'doctorA'), F::account('2120-doctor-payable-in-payout', 'doctorA'),
        F::account('2300-partner-payable', 'partner'), F::account('4110-consult-revenue'), F::account('4140-service-commission')];
    // What we bear, so that a part of it can also go back.
    $borne = [F::account('5150-goodwill'), F::account('5100-perk-discount-expense'), F::account('5105-coupon-promo-expense'),
        F::account('5120-fee-difference-expense'), F::account('5130-token-reward-expense')];
    app(LedgerPoster::class)->post(Book::MoneyBdt, EntryKind::GatewaySettlement, 'opening', (string) Str::uuid7(), [
        JournalLine::debit(F::account('1000-bank'), count($owed) * 10_000), ...array_map(static fn (string $id): JournalLine => JournalLine::credit($id, 10_000), $owed)]);
    app(LedgerPoster::class)->post(Book::MoneyBdt, EntryKind::GatewaySettlement, 'opening', (string) Str::uuid7(), [
        JournalLine::debit(F::account('1200-patient-dues-receivable', 'patient'), 10_000), ...array_map(static fn (string $id): JournalLine => JournalLine::debit($id, 10_000), $borne),
        JournalLine::credit(F::account('1000-bank'), 10_000 + count($borne) * 10_000)]);
    $clock->set('2027-01-15 06:00:00');

    return $clock;
}

function wp24a_id(): string
{
    return (string) Str::uuid7();
}

function wp24a_share(int $taka, string $doctor = WP24A_DOCTOR, bool $passThrough = false): ConsultShare
{
    return new ConsultShare($doctor, $taka, $passThrough);
}

function wp24a_purse(int $cash, int $wallet = 0): Purse
{
    return new Purse(WP24A_PATIENT, $cash, $wallet, WP24A_CARD, true);
}

/** @return array<string, int> only what is not 0 */
function wp24a_said(MoneySums $sums): array
{
    expect($sums->paidTaka + $sums->owedTaka)->toBe($sums->backTaka + $sums->doctorsTaka + $sums->partnersTaka + $sums->oursTaka, 'the day does not add up');

    return array_filter(get_object_vars($sums));
}

it('says of every movement of the books what it was for the patient, the doctor, the partner and us', function (Closure $post, array $sums): void {
    wp24a_books();
    $post(app(Postings::class));

    expect(wp24a_said(app(MoneyFigures::class)->of(Span::day('2027-01-15'))))->toBe($sums);
})->with([
    'a consult, part of it from the wallet' => [fn (Postings $p) => $p->consultPaid(wp24a_id(), 500, wp24a_purse(350, 150), wp24a_share(400)), ['paidTaka' => 500, 'doctorsTaka' => 400, 'oursTaka' => 100]],
    'the money goes to the doctor at once' => [fn (Postings $p) => $p->consultPaid(wp24a_id(), 500, wp24a_purse(500), wp24a_share(400, passThrough: true)), ['paidTaka' => 500, 'doctorsTaka' => 400, 'oursTaka' => 100]],
    'our discounts are ours to bear' => [fn (Postings $p) => $p->consultPaid(wp24a_id(), 500, wp24a_purse(340), wp24a_share(400), new DiscountParts(50, 100, 10)), ['paidTaka' => 340, 'doctorsTaka' => 400, 'oursTaka' => -60]],
    'an order at a partner' => [fn (Postings $p) => $p->sale(wp24a_id(), 300, wp24a_purse(300), WP24A_PARTNER, 255), ['paidTaka' => 300, 'partnersTaka' => 255, 'oursTaka' => 45]],
    'an order that goes back, a part of it from us alone' => [fn (Postings $p) => $p->saleBack(wp24a_id(), WP24A_PARTNER, 255, 200, new MoneyBack([], 300)), ['backTaka' => 300, 'partnersTaka' => -200, 'oursTaka' => -100]],
    'half a consult goes back' => [fn (Postings $p) => $p->refundDecided('booking', wp24a_id(), wp24a_share(400), 200, 100, new MoneyBack([], 200, [WP24A_PATIENT => 50])), ['backTaka' => 250, 'doctorsTaka' => -200, 'oursTaka' => -50]],
    'a refund that closes a due first' => [fn (Postings $p) => $p->refundDecided('booking', wp24a_id(), wp24a_share(400), 400, 100, new MoneyBack([WP24A_PATIENT => 200], 300)), ['backTaka' => 300, 'owedTaka' => -200, 'doctorsTaka' => -400, 'oursTaka' => -100]],
    'a refund with the discounts back' => [fn (Postings $p) => $p->refundDecided('booking', wp24a_id(), wp24a_share(400), 400, 100, new MoneyBack([], 340, [], new DiscountParts(50, 100, 10))), ['backTaka' => 340, 'doctorsTaka' => -400, 'oursTaka' => 60]],
    'a dearer doctor, the difference is owed' => [fn (Postings $p) => $p->doctorChanged(wp24a_id(), wp24a_share(400), wp24a_share(640, WP24A_OTHER), 100, [WP24A_PATIENT => 300]), ['owedTaka' => 300, 'doctorsTaka' => 240, 'oursTaka' => 60]],
    'a dearer doctor, the difference is paid' => [fn (Postings $p) => $p->doctorChanged(wp24a_id(), wp24a_share(400), wp24a_share(640, WP24A_OTHER), 100, [], wp24a_purse(300)), ['paidTaka' => 300, 'doctorsTaka' => 240, 'oursTaka' => 60]],
    'a cheaper doctor, the difference goes back' => [fn (Postings $p) => $p->doctorChanged(wp24a_id(), wp24a_share(400), wp24a_share(240, WP24A_OTHER), 100, [], null, new MoneyBack([], 200)), ['backTaka' => 200, 'doctorsTaka' => -160, 'oursTaka' => -40]],
    'a due is paid: that money came in now' => [fn (Postings $p) => $p->duePaid(wp24a_id(), WP24A_PATIENT, 300, wp24a_purse(300)), ['paidTaka' => 300, 'owedTaka' => -300]],
    'a due is let go' => [fn (Postings $p) => $p->dueWaived(wp24a_id(), WP24A_PATIENT, 300), ['owedTaka' => -300, 'oursTaka' => -300]],
    'the hours of a shift' => [fn (Postings $p) => $p->shiftPay(wp24a_id(), WP24A_DOCTOR, 900), ['doctorsTaka' => 900, 'oursTaka' => -900]],
    'goodwill into a wallet' => [fn (Postings $p) => $p->goodwill(wp24a_id(), WP24A_PATIENT, 120), ['backTaka' => 120, 'oursTaka' => -120]],
    'and out of it again' => [fn (Postings $p) => $p->walletCorrected(wp24a_id(), WP24A_PATIENT, 120), ['backTaka' => -120, 'oursTaka' => 120]],
]);

it('counts nothing where money only moves from one pocket to another', function (Closure $post): void {
    wp24a_books();
    $post(app(Postings::class));

    expect(wp24a_said(app(MoneyFigures::class)->of(Span::day('2027-01-15'))))->toBe([]);
})->with([
    'put aside' => [fn (Postings $p) => $p->walletHeld(wp24a_id(), WP24A_PATIENT, 100)],
    'let go' => [fn (Postings $p) => $p->walletReleased(wp24a_id(), WP24A_PATIENT, 100)],
    'money that bought nothing' => [fn (Postings $p) => $p->moneyUnused(wp24a_id(), WP24A_CARD, 500)],
    'a refund that was decided before is sent' => [fn (Postings $p) => $p->refundSent(wp24a_id(), WP24A_CARD, 250)],
    'a refund into the wallet instead' => [fn (Postings $p) => $p->refundIntoWallet(wp24a_id(), WP24A_PATIENT, 250)],
    'a share becomes ready' => [fn (Postings $p) => $p->earningsReleased(wp24a_id(), WP24A_DOCTOR, 400)],
    'a withdrawal is approved' => [fn (Postings $p) => $p->withdrawalApproved(wp24a_id(), WP24A_DOCTOR, 400)],
    'a payout that is not paid' => [fn (Postings $p) => $p->payoutRefused('payout_item', wp24a_id(), WP24A_DOCTOR, 400)],
    'wallet money that leaves, to a card' => [fn (Postings $p) => $p->walletPayoutSent(wp24a_id(), WP24A_CARD, 100)],
    'wallet money that leaves, to an account' => [fn (Postings $p) => $p->walletPayoutSent(wp24a_id(), null, 100)],
    'wallet money that came back' => [fn (Postings $p) => $p->walletPayoutReturned(wp24a_id(), WP24A_PATIENT, 100)],
]);

it('keeps the fee of the payment company and what the bank paid to doctors apart: neither is a part of a price', function (): void {
    wp24a_books();
    $postings = app(Postings::class);
    $postings->consultPaid(wp24a_id(), 5000, wp24a_purse(5000), wp24a_share(4000));
    $postings->bankPaidUs(wp24a_id(), WP24A_CARD, 4900, 100);
    $postings->payoutPaid(wp24a_id(), WP24A_DOCTOR, 700);
    $postings->payoutReturned(wp24a_id(), WP24A_DOCTOR, 200);

    expect(wp24a_said(app(MoneyFigures::class)->of(Span::day('2027-01-15'))))
        ->toBe(['paidTaka' => 5000, 'doctorsTaka' => 4000, 'oursTaka' => 1000, 'feesTaka' => 100, 'paidOutTaka' => 500]);
});

it('takes a corrected entry back as what it was, on the day of the correction', function (Closure $post, array $sums): void {
    $clock = wp24a_books();
    $entryId = $post(app(Postings::class));
    $clock->advance('1 day');
    app(LedgerPoster::class)->reverse($entryId);

    expect(wp24a_said(app(MoneyFigures::class)->of(Span::day('2027-01-16'))))->toBe($sums)
        ->and(wp24a_said(app(MoneyFigures::class)->of(Span::days('2027-01-15', '2027-01-16'))))->toBe([]);
})->with([
    'a paid consult' => [fn (Postings $p) => $p->consultPaid(wp24a_id(), 500, wp24a_purse(500), wp24a_share(400, passThrough: true)), ['paidTaka' => -500, 'doctorsTaka' => -400, 'oursTaka' => -100]],
    'a difference that was paid' => [fn (Postings $p) => $p->doctorChanged(wp24a_id(), wp24a_share(400), wp24a_share(640, WP24A_OTHER), 100, [], wp24a_purse(300)), ['paidTaka' => -300, 'doctorsTaka' => -240, 'oursTaka' => -60]],
    'a payout' => [fn (Postings $p) => $p->payoutPaid(wp24a_id(), WP24A_DOCTOR, 700), ['paidOutTaka' => -700]],
]);

it('counts money on the day it moved, by the clock of Dhaka: a refund of tomorrow leaves today as it was', function (): void {
    $clock = wp24a_books();
    $figures = app(MoneyFigures::class);
    // 23:59 and 00:01 in Dhaka.
    $clock->set('2027-01-15 17:59:00');
    app(Postings::class)->consultPaid(wp24a_id(), 500, wp24a_purse(500), wp24a_share(400));
    $before = $figures->byDay(Span::days('2027-01-14', '2027-01-16'));
    $clock->set('2027-01-15 18:01:00');
    app(Postings::class)->refundDecided('booking', wp24a_id(), wp24a_share(400), 200, 100, new MoneyBack([], 250));
    $after = $figures->byDay(Span::days('2027-01-14', '2027-01-16'));

    expect(array_keys($before))->toBe(['2027-01-15'])->and(array_keys($after))->toBe(['2027-01-15', '2027-01-16'])
        ->and($after['2027-01-15'])->toEqual($before['2027-01-15'])
        ->and(wp24a_said($after['2027-01-16']))->toBe(['backTaka' => 250, 'doctorsTaka' => -200, 'oursTaka' => -50]);
});

it('knows the field of a consult, also of its refund and its new doctor, and says when money has none', function (): void {
    $this->clock = Pay::boot();
    [$user, $person] = BookingFixtures::signedUp();
    $doctor = CalendarFixtures::doctor();
    $booking = Pay::booked($user, $person->id, BookingFixtures::slot($doctor, '2027-01-17 09:00'));
    Pay::paid($user, $booking->id);
    $other = Pay::booked($user, $person->id, BookingFixtures::slot($doctor, '2027-01-18 09:00'));
    Pay::paid($user, $other->id);
    Pay::pass($booking->refresh(), 800);
    $this->clock->set('2027-01-17 17:00:00');
    MyBookingFixtures::cancel($user, $other->id, 5000, 'original_method');
    app(SettleBookingDebts::class)->handle($other->id);
    app(Postings::class)->goodwill(wp24a_id(), $user->id, 70);

    $rows = app(MoneyFigures::class)->byField(Span::days('2027-01-15', '2027-01-17'));
    $said = [];
    foreach ($rows as $row) {
        $said[] = [$row['day'], $row['field'], wp24a_said($row['sums'])];
    }
    $field = $booking->speciality_id;
    expect($other->speciality_id)->toBe($field)->and($said)->toBe([
        // Two consults of 500, and 300 more that are owed for the dearer doctor.
        ['2027-01-15', $field, ['paidTaka' => 1000, 'owedTaka' => 300, 'doctorsTaka' => 1040, 'oursTaka' => 260]],
        ['2027-01-17', $field, ['backTaka' => 250, 'doctorsTaka' => -200, 'oursTaka' => -50]],
        ['2027-01-17', null, ['backTaka' => 70, 'oursTaka' => -70]],
    ]);
});

it('says for each doctor what came and what the bank paid, from the books alone', function (): void {
    wp24a_books();
    $postings = app(Postings::class);
    $postings->consultPaid(wp24a_id(), 500, wp24a_purse(500), wp24a_share(400));
    $postings->consultPaid(wp24a_id(), 500, wp24a_purse(500), wp24a_share(400, WP24A_OTHER));
    $postings->refundDecided('booking', wp24a_id(), wp24a_share(400, WP24A_OTHER), 200, 100, new MoneyBack([], 250));
    $postings->shiftPay(wp24a_id(), WP24A_DOCTOR, 900);
    $postings->withdrawalApproved(wp24a_id(), WP24A_DOCTOR, 600);
    $postings->payoutPaid(wp24a_id(), WP24A_DOCTOR, 600);

    expect(app(MoneyFigures::class)->ofDoctors(Span::day('2027-01-15')))
        ->toBe([WP24A_DOCTOR => ['partTaka' => 1300, 'paidOutTaka' => 600], WP24A_OTHER => ['partTaka' => 200, 'paidOutTaka' => 0]])
        ->and(app(MoneyFigures::class)->ofDoctors(Span::day('2027-01-14')))->toBe([]);
});

it('says what stands open now: dues, wallets, money to send back, doctors and partners', function (): void {
    wp24a_books();
    app(Postings::class)->walletHeld(wp24a_id(), WP24A_PATIENT, 100);

    expect(app(MoneyFigures::class)->open())->toBe(['duesTaka' => 10_000, 'walletsTaka' => 20_000, 'toSendBackTaka' => 10_000, 'doctorsTaka' => 30_000, 'partnersTaka' => 10_000]);
});

it('asks the books once, however long the time is', function (): void {
    wp24a_books();
    foreach (range(1, 5) as $i) {
        app(Postings::class)->consultPaid(wp24a_id(), 500, wp24a_purse(500), wp24a_share(400));
    }
    foreach (['of', 'byDay', 'byField', 'ofDoctors'] as $way) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(MoneyFigures::class)->{$way}(Span::days('2027-01-01', '2027-12-31'));
        expect(DB::getQueryLog())->toHaveCount(1, $way);
    }
});

it('knows every account and every kind of entry of the money book: a new one is placed by a person, not by chance', function (): void {
    $accounts = array_values(array_filter(ChartOfAccounts::codes(), static fn (string $code): bool => ChartOfAccounts::book($code) === Book::MoneyBdt));

    expect(array_values(array_diff($accounts, MoneyFigures::accounts())))->toBe([])
        ->and(array_values(array_diff(array_map(static fn (EntryKind $kind): string => $kind->value, EntryKind::cases()), MoneyFigures::kinds())))->toBe([]);
});
