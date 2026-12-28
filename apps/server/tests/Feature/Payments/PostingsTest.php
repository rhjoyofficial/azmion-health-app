<?php

declare(strict_types=1);

use App\Core\Ledger\Book;
use App\Core\Ledger\EntryKind;
use App\Core\Ledger\JournalLine;
use App\Core\Ledger\LedgerPoster;
use App\Core\Ledger\Models\JournalEntry;
use App\Core\Ledger\NegativeBalance;
use App\Modules\Payments\Support\ConsultShare;
use App\Modules\Payments\Support\MoneyBack;
use App\Modules\Payments\Support\Postings;
use App\Modules\Payments\Support\Purse;
use Illuminate\Database\UniqueConstraintViolationException;
use Tests\Feature\Core\Ledger\LedgerFixtures as F;

/*
 * The table of plan-WP-13 decision 17, line by line: accounts, sums, kind and source of every entry, and that a second call for the
 * same source is refused. The numbers are those of the plan: fee 500, our share 20 % = 100, the doctor's share 400.
 */

const PAY13_PATIENT = '01a26990-0000-7000-8000-000000000001';
const PAY13_DOCTOR_A = '01a26990-0000-7000-8000-00000000000a';
const PAY13_DOCTOR_B = '01a26990-0000-7000-8000-00000000000b';
const PAY13_SOURCE = '01a26990-0000-7000-8000-0000000000aa';
const PAY13_CARD = '1100-gateway-clearing';

/** Every account that may not go below zero gets 10,000 first, so a line can be read alone. */
function pay13_opening(): void
{
    F::seedChart();
    $owed = [
        F::account('2200-patient-wallet', 'patient'), F::account('2220-patient-wallet-held', 'patient'), F::account('2210-refunds-owed'),
        F::account('2100-doctor-payable-pending', 'doctorA'), F::account('2110-doctor-payable-available', 'doctorA'),
        F::account('2120-doctor-payable-in-payout', 'doctorA'), F::account('4110-consult-revenue'), F::account('4100-platform-fee-revenue'),
    ];
    app(LedgerPoster::class)->post(Book::MoneyBdt, EntryKind::GatewaySettlement, 'opening', PAY13_SOURCE, [
        JournalLine::debit(F::account('1000-bank'), count($owed) * 10_000), ...array_map(fn (string $id) => JournalLine::credit($id, 10_000), $owed),
    ]);
    app(LedgerPoster::class)->post(Book::MoneyBdt, EntryKind::DueSettled, 'opening', PAY13_SOURCE, [
        JournalLine::debit(F::account('1200-patient-dues-receivable', 'patient'), 10_000), JournalLine::credit(F::account('1000-bank'), 10_000),
    ]);
}

/** @return array<string, int> "code" or "code owner" => debit minus credit, in the order of the account names */
function pay13_lines(string $entryId): array
{
    $names = [PAY13_PATIENT => ' patient', PAY13_DOCTOR_A => ' A', PAY13_DOCTOR_B => ' B'];
    $lines = [];
    foreach (JournalEntry::query()->with('lines.account')->findOrFail($entryId)->lines as $line) {
        $lines[substr($line->account->code, 0, 4).($names[$line->account->owner_id] ?? '')] = $line->debit_amount - $line->credit_amount;
    }
    ksort($lines);

    return $lines;
}

function pay13_share(int $taka, string $doctor = PAY13_DOCTOR_A, bool $passThrough = false, bool $released = false): ConsultShare
{
    return new ConsultShare($doctor, $taka, $passThrough, $released);
}

function pay13_purse(int $cash, int $wallet = 0, bool $held = true, string $from = PAY13_CARD): Purse
{
    return new Purse(PAY13_PATIENT, $cash, $wallet, $from, $held);
}

it('writes the lines of the plan, with the kind and the source of the plan, and refuses the same source twice', function (Closure $post, array $lines, EntryKind $kind, string $source): void {
    pay13_opening();
    $entryId = $post(app(Postings::class));

    ksort($lines);
    expect(pay13_lines($entryId))->toBe($lines)
        ->and(array_sum($lines))->toBe(0);
    $entry = JournalEntry::query()->findOrFail($entryId);
    expect([$entry->book, $entry->kind, $entry->source_type, $entry->source_id])->toBe([Book::MoneyBdt, $kind, $source, PAY13_SOURCE]);
    F::runCommitChecksNow();

    expect(fn () => DB::transaction(fn () => $post(app(Postings::class))))->toThrow(UniqueConstraintViolationException::class, 'journal_entries_one_per_source');
})->with([
    'P1 the wallet part is put aside' => [
        fn (Postings $p) => $p->walletHeld(PAY13_SOURCE, PAY13_PATIENT, 100),
        ['2200 patient' => 100, '2220 patient' => -100], EntryKind::WalletHeld, 'payment'],
    'P2 the bank confirms 400, 100 were put aside' => [
        fn (Postings $p) => $p->consultPaid(PAY13_SOURCE, 500, pay13_purse(400, 100), ConsultShare::none()),
        ['1100' => 400, '2220 patient' => 100, '4110' => -500], EntryKind::CheckoutSettled, 'checkout'],
    'P2 by the wallet alone (decision 9)' => [
        fn (Postings $p) => $p->consultPaid(PAY13_SOURCE, 500, pay13_purse(0, 500, held: false), ConsultShare::none()),
        ['2200 patient' => 500, '4110' => -500], EntryKind::CheckoutSettled, 'checkout'],
    'P2 of a held payment that was released (decision 15)' => [
        fn (Postings $p) => $p->consultPaid(PAY13_SOURCE, 500, pay13_purse(500, from: '2210-refunds-owed'), ConsultShare::none()),
        ['2210' => 500, '4110' => -500], EntryKind::CheckoutSettled, 'checkout'],
    'P3 the share of the doctor' => [
        fn (Postings $p) => $p->consultPaid(PAY13_SOURCE, 500, pay13_purse(500), pay13_share(400)),
        ['4110' => 400, '2100 A' => -400], EntryKind::FeeSplit, 'checkout'],
    'P2 with pass_through (decision 18)' => [
        fn (Postings $p) => $p->consultPaid(PAY13_SOURCE, 600, pay13_purse(600), pay13_share(500, passThrough: true)),
        ['1100' => 600, '2100 A' => -500, '4100' => -100], EntryKind::CheckoutSettled, 'checkout'],
    'P4 the wallet part goes back' => [
        fn (Postings $p) => $p->walletReleased(PAY13_SOURCE, PAY13_PATIENT, 100),
        ['2220 patient' => 100, '2200 patient' => -100], EntryKind::WalletReleased, 'payment'],
    'P5 money that buys nothing' => [
        fn (Postings $p) => $p->moneyUnused(PAY13_SOURCE, PAY13_CARD, 400),
        ['1100' => 400, '2210' => -400], EntryKind::PaymentUnused, 'payment'],
    'P6 a late cancel, half to the card' => [
        fn (Postings $p) => $p->refundDecided('booking', PAY13_SOURCE, pay13_share(400), 200, 100, new MoneyBack(owedTaka: 250)),
        ['2100 A' => 200, '4110' => 50, '2210' => -250], EntryKind::Refund, 'booking'],
    'P6 after the share was released' => [
        fn (Postings $p) => $p->refundDecided('booking', PAY13_SOURCE, pay13_share(400, released: true), 200, 100, new MoneyBack(owedTaka: 250)),
        ['2110 A' => 200, '4110' => 50, '2210' => -250], EntryKind::Refund, 'booking'],
    'P6b a complaint, we alone' => [
        fn (Postings $p) => $p->refundDecided('refund_by_hand', PAY13_SOURCE, pay13_share(400), 0, 100, new MoneyBack(owedTaka: 500)),
        ['4110' => 100, '5150' => 400, '2210' => -500], EntryKind::Refund, 'refund_by_hand'],
    'P6c a late cancel after a pass, the due first' => [
        fn (Postings $p) => $p->refundDecided('booking', PAY13_SOURCE, pay13_share(480), 240, 120, new MoneyBack(dues: [PAY13_PATIENT => 100], owedTaka: 200)),
        ['2100 A' => 240, '4110' => 60, '1200 patient' => -100, '2210' => -200], EntryKind::Refund, 'booking'],
    'P6d pass_through, we alone' => [
        fn (Postings $p) => $p->refundDecided('refund_by_hand', PAY13_SOURCE, pay13_share(500, passThrough: true), 0, 100, new MoneyBack(owedTaka: 150)),
        ['4100' => 100, '5150' => 50, '2210' => -150], EntryKind::Refund, 'refund_by_hand'],
    'decision 18: half of 600 with pass_through' => [
        fn (Postings $p) => $p->refundDecided('booking', PAY13_SOURCE, pay13_share(500, passThrough: true), 250, 100, new MoneyBack(owedTaka: 300)),
        ['2100 A' => 250, '4100' => 50, '2210' => -300], EntryKind::Refund, 'booking'],
    'the doctor gives more than goes back: the rest is ours' => [
        fn (Postings $p) => $p->refundDecided('booking', PAY13_SOURCE, pay13_share(400), 400, 0, new MoneyBack(owedTaka: 100)),
        ['2100 A' => 400, '4110' => -300, '2210' => -100], EntryKind::Refund, 'booking'],
    'P7 the bank says the refund is done' => [
        fn (Postings $p) => $p->refundSent(PAY13_SOURCE, PAY13_CARD, 250),
        ['2210' => 250, '1100' => -250], EntryKind::RefundSent, 'refund'],
    'P8 the same half into the wallet' => [
        fn (Postings $p) => $p->refundDecided('booking', PAY13_SOURCE, pay13_share(400), 200, 100, new MoneyBack(wallets: [PAY13_PATIENT => 250])),
        ['2100 A' => 200, '4110' => 50, '2200 patient' => -250], EntryKind::Refund, 'booking'],
    'decision 23 and 25: a refund into the wallet instead' => [
        fn (Postings $p) => $p->refundIntoWallet(PAY13_SOURCE, PAY13_PATIENT, 250),
        ['2210' => 250, '2200 patient' => -250], EntryKind::WalletAdjusted, 'refund'],
    'P9 a dearer doctor, the difference is a due' => [
        fn (Postings $p) => $p->doctorChanged(PAY13_SOURCE, pay13_share(400), pay13_share(480, PAY13_DOCTOR_B), 100, dues: [PAY13_PATIENT => 100]),
        ['2100 A' => 400, '1200 patient' => 100, '2100 B' => -480, '4110' => -20], EntryKind::FeeDifference, 'booking_intervention'],
    'P9b the same, paid now' => [
        fn (Postings $p) => $p->doctorChanged(PAY13_SOURCE, pay13_share(400), pay13_share(480, PAY13_DOCTOR_B), 100, paid: pay13_purse(60, 40)),
        ['2100 A' => 400, '2220 patient' => 40, '1100' => 60, '2100 B' => -480, '4110' => -20], EntryKind::FeeDifference, 'booking_intervention'],
    'P10 a cheaper doctor' => [
        fn (Postings $p) => $p->doctorChanged(PAY13_SOURCE, pay13_share(400), pay13_share(320, PAY13_DOCTOR_B), 100, back: new MoneyBack(wallets: [PAY13_PATIENT => 100])),
        ['2100 A' => 400, '4110' => 20, '2100 B' => -320, '2200 patient' => -100], EntryKind::FeeDifference, 'booking_intervention'],
    'decision 18: pass_through, 500 to 600 as a due' => [
        fn (Postings $p) => $p->doctorChanged(PAY13_SOURCE, pay13_share(500, passThrough: true), pay13_share(600, PAY13_DOCTOR_B, true), 100, dues: [PAY13_PATIENT => 100]),
        ['2100 A' => 500, '1200 patient' => 100, '2100 B' => -600], EntryKind::FeeDifference, 'booking_intervention'],
    'P11 a due is paid with the next booking' => [
        fn (Postings $p) => $p->duePaid(PAY13_SOURCE, PAY13_PATIENT, 100, pay13_purse(400)),
        ['1100' => 100, '1200 patient' => -100], EntryKind::DueSettled, 'patient_due'],
    'P12 a due is waived' => [
        fn (Postings $p) => $p->dueWaived(PAY13_SOURCE, PAY13_PATIENT, 100),
        ['5120' => 100, '1200 patient' => -100], EntryKind::DueWaived, 'patient_due'],
    'P13 the share is released' => [
        fn (Postings $p) => $p->earningsReleased(PAY13_SOURCE, PAY13_DOCTOR_A, 400),
        ['2100 A' => 400, '2110 A' => -400], EntryKind::EarningsReleased, 'doctor_earning'],
    'P14 a withdrawal is approved' => [
        fn (Postings $p) => $p->withdrawalApproved(PAY13_SOURCE, PAY13_DOCTOR_A, 1000),
        ['2110 A' => 1000, '2120 A' => -1000], EntryKind::PayoutApproved, 'withdrawal_request'],
    'P14 and paid' => [
        fn (Postings $p) => $p->payoutPaid(PAY13_SOURCE, PAY13_DOCTOR_A, 1000),
        ['2120 A' => 1000, '1000' => -1000], EntryKind::PayoutPaid, 'payout_item'],
    'P15 the bank refuses the payout' => [
        fn (Postings $p) => $p->payoutRefused('payout_item', PAY13_SOURCE, PAY13_DOCTOR_A, 1000),
        ['2120 A' => 1000, '2110 A' => -1000], EntryKind::PayoutFailed, 'payout_item'],
    'P15b the bank sends it back days later' => [
        fn (Postings $p) => $p->payoutReturned(PAY13_SOURCE, PAY13_DOCTOR_A, 1000),
        ['1000' => 1000, '2110 A' => -1000], EntryKind::PayoutFailed, 'payout_item'],
    'P16 six duty hours at 400' => [
        fn (Postings $p) => $p->shiftPay(PAY13_SOURCE, PAY13_DOCTOR_A, 2400),
        ['5140' => 2400, '2100 A' => -2400], EntryKind::ShiftPay, 'doctor_earning'],
    'P17 the payment company pays us and keeps 9' => [
        fn (Postings $p) => $p->bankPaidUs(PAY13_SOURCE, PAY13_CARD, 391, 9),
        ['1000' => 391, '5110' => 9, '1100' => -400], EntryKind::GatewaySettlement, 'settlement_import'],
    'P18 wallet money is agreed to go out' => [
        fn (Postings $p) => $p->walletPayoutAgreed(PAY13_SOURCE, PAY13_PATIENT, 300),
        ['2200 patient' => 300, '2210' => -300], EntryKind::WalletPayout, 'wallet_payout'],
    'P18 sent to the card' => [
        fn (Postings $p) => $p->walletPayoutSent(PAY13_SOURCE, PAY13_CARD, 300),
        ['2210' => 300, '1100' => -300], EntryKind::WalletPayoutSent, 'wallet_payout'],
    'P18 sent to an account' => [
        fn (Postings $p) => $p->walletPayoutSent(PAY13_SOURCE, null, 300),
        ['2210' => 300, '1000' => -300], EntryKind::WalletPayoutSent, 'wallet_payout'],
    'P18 did not arrive (decision 29)' => [
        fn (Postings $p) => $p->walletPayoutFailed(PAY13_SOURCE, PAY13_PATIENT, 300),
        ['2210' => 300, '2200 patient' => -300], EntryKind::WalletPayoutFailed, 'wallet_payout'],
    'P15b for wallet money' => [
        fn (Postings $p) => $p->walletPayoutReturned(PAY13_SOURCE, PAY13_PATIENT, 300),
        ['1000' => 300, '2200 patient' => -300], EntryKind::WalletPayoutFailed, 'wallet_payout'],
    'P19 goodwill by hand' => [
        fn (Postings $p) => $p->goodwill(PAY13_SOURCE, PAY13_PATIENT, 200),
        ['5150' => 200, '2200 patient' => -200], EntryKind::WalletAdjusted, 'wallet_adjustment'],
]);

it('writes P2 and P3 for one consult, and only P2 when the doctor is paid by the hour (decision 19)', function (): void {
    pay13_opening();
    $postings = app(Postings::class);

    $postings->consultPaid(PAY13_SOURCE, 500, pay13_purse(400, 100), pay13_share(400));
    $kinds = JournalEntry::query()->where('source_type', 'checkout')->where('source_id', PAY13_SOURCE)->orderBy('id')->get()
        ->mapWithKeys(fn (JournalEntry $entry): array => [$entry->kind->value => pay13_lines($entry->id)])->all();
    expect($kinds)->toBe(['checkout_settled' => ['1100' => 400, '2220 patient' => 100, '4110' => -500], 'fee_split' => ['2100 A' => -400, '4110' => 400]]);

    $byTheHour = '01a26990-0000-7000-8000-0000000000ab';
    $postings->consultPaid($byTheHour, 500, pay13_purse(500), ConsultShare::none());
    expect(JournalEntry::query()->where('source_id', $byTheHour)->pluck('kind')->all())->toBe([EntryKind::CheckoutSettled]);
});

it('gives the bank money to the due first, the consult takes the rest (decision 17: 550 wallet, 50 card, due 100, fee 500)', function (): void {
    pay13_opening();
    $postings = app(Postings::class);
    $purse = pay13_purse(50, 550);

    $due = $postings->duePaid(PAY13_SOURCE, PAY13_PATIENT, 100, $purse);
    $consult = $postings->consultPaid(PAY13_SOURCE, 500, $purse, ConsultShare::none());

    expect(pay13_lines($due))->toBe(['1100' => 50, '1200 patient' => -100, '2220 patient' => 50])
        ->and(pay13_lines($consult))->toBe(['2220 patient' => 500, '4110' => -500])
        ->and($purse->isEmpty())->toBeTrue();
});

it('writes nothing where nothing moves: a refund of 0 with nothing to take from the doctor', function (): void {
    pay13_opening();

    expect(app(Postings::class)->refundDecided('booking', PAY13_SOURCE, pay13_share(400), 0, 100, new MoneyBack))->toBeNull()
        ->and(JournalEntry::query()->where('source_type', 'booking')->exists())->toBeFalse();
});

it('takes the part of the doctor although nothing goes back, with the booking as the source (decision 21)', function (): void {
    pay13_opening();
    $entry = app(Postings::class)->refundDecided('booking', PAY13_SOURCE, pay13_share(400), 200, 100, new MoneyBack);

    expect(pay13_lines((string) $entry))->toBe(['2100 A' => 200, '4110' => -200]);
});

it('never hands out more than a basket was paid with, and never leaves a wallet below zero', function (): void {
    pay13_opening();
    $postings = app(Postings::class);

    expect(fn () => $postings->consultPaid(PAY13_SOURCE, 501, pay13_purse(400, 100), ConsultShare::none()))->toThrow(LogicException::class)
        ->and(fn () => $postings->walletHeld(PAY13_SOURCE, PAY13_PATIENT, 10_001))->toThrow(NegativeBalance::class);
});
