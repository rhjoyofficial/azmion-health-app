<?php

declare(strict_types=1);

use App\Core\DataRights\ExportBundle;
use App\Core\DataRights\PersonDataMap;
use App\Core\DataRights\PersonDataRegistry;
use App\Core\Ledger\LedgerAccounts;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Payments\DataRights\MoneySection;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\Invoice;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Models\MoneyDifference;
use App\Modules\Payments\Models\PatientDue;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Models\SettlementRow;
use App\Modules\Payments\Support\Postings;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\ErasureFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\RightsFixtures;

/*
 * plan-WP-13 decision 48: the money of a person in the copy of their data and at a deletion. The rows stay for the years of the money;
 * every free word in them goes with the account of the payer.
 */

const MONEY_WORDS = 'Rahima rang and was upset';

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    Pay::books();
    DeletionFixtures::everythingIsBuilt();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    [$this->mother, $this->motherPerson] = BookingFixtures::signedUp();
    DB::table('persons')->update(['preferred_language' => 'en']);
    /** A paid basket: who it was for, who paid it. */
    $this->basket = function (Person $for, User $payer, int $taka = 500, array $payment = []): Payment {
        $checkout = Checkout::factory()->paid()->create(['person_id' => $for->id, 'payer_user_id' => $payer->id, 'subtotal_taka' => $taka, 'total_taka' => $taka, 'money_paid_taka' => $taka]);

        return Payment::factory()->paid()->create(['checkout_id' => $checkout->id, 'amount_taka' => $taka, 'validated_at' => $this->clock->now(), ...$payment]);
    };
    /** The lines of the money in the copy of this person: label and parts, words as "[word]". @return list<string> */
    $this->copy = function (Person $person): array {
        $bundle = new ExportBundle;
        app(PersonDataRegistry::class)->section(MoneySection::KEY)?->export($person->id, $bundle);
        $lines = $bundle->sections()[MoneySection::KEY]['lines'];

        return array_map(static fn (array $line): string => $line['label'].': '.implode(' ', array_map(static fn (string|array $part): string => is_array($part) ? "[{$part['word']}]" : $part, $line['parts'])), $lines);
    };
});

afterEach(fn () => RightsFixtures::cleanFiles());

describe('in the copy of the data', function (): void {
    it('stands what was paid for them and what they paid: number, day, sum, state, and nothing else', function (): void {
        $own = ($this->basket)($this->person, $this->user);
        $byMother = ($this->basket)($this->person, $this->mother, 700);
        ($this->basket)($this->motherPerson, $this->mother, 900);
        Payment::factory()->create(['checkout_id' => $own->checkout_id, 'status' => 'failed']);

        expect(($this->copy)($this->person))->toBe([
            "money_payment: {$own->tran_id} 2027-01-15 ৳500 [money_payment.paid]",
            "money_payment: {$byMother->tran_id} 2027-01-15 ৳700 [money_payment.paid]",
        ])
            // The mother reads the same four facts about hers, and no name of whom it was for.
            ->and(($this->copy)($this->motherPerson))->toHaveCount(2)->each->not->toContain((string) $this->person->display_name);
    });

    it('stands a payment for somebody who has left the family since, and not for whom it was', function (): void {
        $payment = ($this->basket)($this->person, $this->mother, 700);

        expect(($this->copy)($this->motherPerson))->toBe(["money_payment: {$payment->tran_id} 2027-01-15 ৳700 [money_payment.paid]"]);
    });

    it('stand refunds, dues, papers and the wallet with every movement', function (): void {
        $payment = ($this->basket)($this->person, $this->user);
        Refund::factory()->walkedTo('initiated')->create(['checkout_id' => $payment->checkout_id, 'payment_id' => $payment->id, 'amount_taka' => 200, 'cash_taka' => 200, 'wallet_taka' => 0]);
        Invoice::factory()->create(['checkout_id' => $payment->checkout_id, 'payment_id' => $payment->id, 'number' => 'RCT-2027-000001', 'issued_at' => $this->clock->now()]);
        PatientDue::factory()->create(['person_id' => $this->person->id, 'payer_user_id' => $this->user->id, 'amount_taka' => 300]);
        Pay::wallet($this->user->id, 250);
        Pay::wallet($this->user->id, 50);
        Pay::wallet($this->mother->id, 999);
        app(Postings::class)->walletHeld((string) Str::uuid7(), $this->user->id, 120);

        expect(array_slice(($this->copy)($this->person), 1))->toBe([
            'money_refund: 2027-01-15 ৳200 [money_refund_to.original_method] [money_refund.initiated]', 'money_due: 2027-01-15 ৳300 [money_due.open]',
            'money_paper: [money_paper.receipt] RCT-2027-000001 2027-01-15 ৳500',
            'money_wallet_move: 2027-01-15 +৳250', 'money_wallet_move: 2027-01-15 +৳50', 'money_wallet_move: 2027-01-15 -৳120', 'money_wallet: ৳180', 'money_wallet_held: ৳120',
        ]);
    });

    it('stands the last try of a refund, as on the page of the payment: one that failed too, and none that was tried again', function (): void {
        $payment = ($this->basket)($this->person, $this->user);
        $try = fn (string $status, array $more = []): Refund => Refund::factory()->walkedTo($status)->create(['checkout_id' => $payment->checkout_id, 'payment_id' => $payment->id, 'amount_taka' => 200, 'cash_taka' => 200, 'wallet_taka' => 0, ...$more]);
        $refunds = fn (): array => array_slice(($this->copy)($this->person), 1);
        $try('rejected', ['cause_ref' => (string) Str::uuid7()]);
        $first = $try('failed');
        expect($refunds())->toBe(['money_refund: 2027-01-15 ৳200 [money_refund_to.original_method] [money_refund.failed]']);

        $try('initiated', ['retry_of_id' => $first->id]);
        expect($refunds())->toBe(['money_refund: 2027-01-15 ৳200 [money_refund_to.original_method] [money_refund.initiated]']);
    });

    it('never stands what the office wrote about them', function (): void {
        $payment = ($this->basket)($this->person, $this->user, payment: ['hold_note' => MONEY_WORDS]);
        PatientDue::factory()->create(['person_id' => $this->person->id, 'payer_user_id' => $this->user->id, 'status' => 'waived', 'waived_by' => $this->mother->id, 'waive_reason' => MONEY_WORDS]);
        MoneyApproval::factory()->create(['beneficiary_user_id' => $this->user->id, 'reason' => MONEY_WORDS]);
        MoneyDifference::factory()->create(['payment_id' => $payment->id, 'status' => 'solved', 'solved_by' => $this->mother->id, 'solved_at' => $this->clock->now(), 'note' => MONEY_WORDS]);

        expect(implode("\n", ($this->copy)($this->person)))->toContain('[money_due.waived]')->not->toContain('Rahima');
    });

    it('has a word for everything that can stand there, in both languages, on the page somebody reads', function (): void {
        $labels = ['money_payment', 'money_refund', 'money_due', 'money_paper', 'money_wallet', 'money_wallet_held', 'money_wallet_move'];
        $values = ['money_payment' => ['on_hold', 'closed', 'paid', 'partially_refunded', 'refunded'], 'money_refund' => ['requested', 'approved', 'initiated', 'succeeded', 'failed'],
            'money_refund_to' => ['wallet', 'original_method'], 'money_due' => ['open', 'paid', 'waived', 'netted'], 'money_paper' => ['receipt', 'invoice', 'credit_note']];
        foreach (['en', 'bn'] as $locale) {
            $words = json_decode((string) file_get_contents(lang_path("json/accounts_export/{$locale}.json")), true);
            foreach ($labels as $label) {
                expect($words)->toHaveKey("accounts_export.label.{$label}");
            }
            foreach ($values as $group => $all) {
                foreach ($all as $value) {
                    expect(array_key_exists("accounts_export.value.{$group}.{$value}", $words))->toBeTrue("{$locale} {$group}.{$value}");
                }
            }
        }
        $payment = ($this->basket)($this->person, $this->user);
        [, $job] = RightsFixtures::export($this->user, $this->person);
        $page = html_entity_decode(RightsFixtures::zip((string) $job->file_id)['summary.html'], ENT_QUOTES | ENT_HTML5);
        expect($page)->toContain($payment->tran_id)->toContain('৳500')->not->toContain('accounts_export.');
    });
});

describe('at a deletion', function (): void {
    beforeEach(function (): void {
        $this->office = User::factory()->kind('staff')->create();
        /** Every place with words about this payer. @return Closure(): array<string, mixed> what stands there now */
        $this->words = function (Person $for, User $payer): Closure {
            $payment = ($this->basket)($for, $payer, payment: ['hold_note' => MONEY_WORDS]);
            $refund = Refund::factory()->walkedTo('succeeded')->create(['checkout_id' => $payment->checkout_id, 'payment_id' => $payment->id, 'amount_taka' => 200, 'cash_taka' => 200, 'wallet_taka' => 0, 'completed_at' => $this->clock->now(),
                'rule_snapshot' => ['rule_bp' => 10000, 'note' => MONEY_WORDS, 'sent_at' => '2027-01-15T06:00:00Z']]);
            $due = PatientDue::factory()->create(['person_id' => $for->id, 'payer_user_id' => $payer->id, 'status' => 'waived', 'waived_by' => $this->office->id, 'waive_reason' => MONEY_WORDS]);
            // The booking of the due is over, so it holds nobody back.
            DB::table('bookings')->where('status', 'pending_payment')->update(['status' => 'expired', 'pay_by' => null]);
            $approval = MoneyApproval::factory()->create(['beneficiary_user_id' => $payer->id, 'reason' => MONEY_WORDS]);
            $approval->update(['status' => 'refused', 'decided_by' => User::factory()->kind('staff')->create()->id, 'decided_at' => $this->clock->now()]);
            $solved = ['status' => 'solved', 'solved_by' => $this->office->id, 'solved_at' => $this->clock->now(), 'note' => MONEY_WORDS];
            $ofPayment = MoneyDifference::factory()->create(['payment_id' => $payment->id, ...$solved]);
            $ofRefund = MoneyDifference::factory()->create(['kind' => 'refund_unknown', 'payment_id' => null, 'refund_id' => $refund->id, ...$solved]);
            // What the night finds names the paper or the account alone (CompareSums).
            $ofPaper = MoneyDifference::factory()->create(['kind' => 'paper', 'payment_id' => null, 'invoice_id' => Invoice::factory()->create(['checkout_id' => $payment->checkout_id, 'person_id' => $for->id])->id, ...$solved]);
            $ofWallet = MoneyDifference::factory()->create(['kind' => 'ledger', 'payment_id' => null, 'ledger_account_id' => app(LedgerAccounts::class)->forOwner('2200-patient-wallet', 'user', $payer->id), ...$solved]);
            $settled = SettlementRow::factory()->create(['payment_id' => $payment->id, 'resolution_note' => MONEY_WORDS]);
            $ofReport = MoneyDifference::factory()->create(['payment_id' => null, 'settlement_row_id' => $settled->id, ...$solved]);
            $all = [$ofPayment, $ofRefund, $ofPaper, $ofWallet, $ofReport];

            return static fn (): array => ['payment' => $payment->refresh()->hold_note, 'refund' => $refund->refresh()->rule_snapshot, 'due' => $due->refresh()->waive_reason,
                'approval' => $approval->refresh()->reason, 'line' => $settled->refresh()->resolution_note, 'differences' => array_map(static fn (MoneyDifference $one): ?string => $one->refresh()->note, $all)];
        };
        $this->full = ['payment' => MONEY_WORDS, 'refund' => ['rule_bp' => 10000, 'note' => MONEY_WORDS, 'sent_at' => '2027-01-15T06:00:00Z'], 'due' => MONEY_WORDS, 'approval' => MONEY_WORDS, 'line' => MONEY_WORDS,
            'differences' => array_fill(0, 5, MONEY_WORDS)];
        $this->empty = ['payment' => null, 'refund' => ['rule_bp' => 10000, 'sent_at' => '2027-01-15T06:00:00Z'], 'due' => '(erased)', 'approval' => '(erased text)', 'line' => '(erased text)', 'differences' => array_fill(0, 5, '(erased text)')];
    });

    it('loses every word about the payer, keeps the rows, and says so', function (): void {
        $own = ($this->words)($this->person, $this->user);
        $others = ($this->words)($this->motherPerson, $this->mother);
        $request = ErasureFixtures::run(ErasureFixtures::due($this->clock, $this->person));

        expect($request->status)->toBe('done')->and($own())->toEqual($this->empty)->and($others())->toEqual($this->full);
        $outcome = ErasureFixtures::outcome($request);
        foreach (['payments' => 'hold_note', 'refunds' => 'rule_snapshot', 'patient_dues' => 'waive_reason', 'money_approvals' => 'reason'] as $table => $column) {
            expect($outcome[$table])->toBe(["1 anonymised ({$column})", '1 kept (part of the money records, retention.finance.years, plan-WP-13 decision 48)']);
        }
        expect($outcome['money_differences'])->toBe(['5 anonymised (note)'])->and($outcome['checkouts'][0])->toStartWith('1 kept')
            ->and(ErasureFixtures::log($this->person))->toHaveKeys(['payments anonymised', 'refunds anonymised', 'patient_dues anonymised', 'money_approvals anonymised', 'money_differences anonymised']);
    });

    it('goes with the payer and not with the person it was paid for', function (): void {
        $byMother = ($this->words)($this->person, $this->mother);
        ErasureFixtures::run(ErasureFixtures::due($this->clock, $this->person));
        expect($byMother())->toEqual($this->full);

        ErasureFixtures::run(ErasureFixtures::due($this->clock, $this->motherPerson));
        expect($byMother())->toEqual($this->empty);
    });

    it('leaves the proof about the office: why a limit was changed, and words of a request of somebody else', function (): void {
        $limit = MoneyApproval::factory()->create(['kind' => 'setting_value', 'payload' => ['key' => 'x', 'value' => 1], 'reason' => 'The board decided it']);
        $limit->update(['status' => 'refused', 'decided_by' => $this->office->id, 'decided_at' => $this->clock->now()]);
        // A line of the bank that belongs to no payment of ours, and an account of the house.
        $solved = ['payment_id' => null, 'status' => 'solved', 'solved_by' => $this->office->id, 'solved_at' => $this->clock->now(), 'note' => MONEY_WORDS];
        $ofNobody = MoneyDifference::factory()->create(['settlement_row_id' => SettlementRow::factory()->create(['payment_id' => null, 'match_status' => 'missing_payment'])->id, ...$solved]);
        $ofHouse = MoneyDifference::factory()->create(['kind' => 'ledger', 'ledger_account_id' => app(LedgerAccounts::class)->shared('1000-bank'), ...$solved]);
        ErasureFixtures::run(ErasureFixtures::due($this->clock, $this->person));

        expect($limit->refresh()->reason)->toBe('The board decided it')->and($ofNobody->refresh()->note)->toBe(MONEY_WORDS)->and($ofHouse->refresh()->note)->toBe(MONEY_WORDS);
    });

    it('has a map row for every free word of the money, and an eraser that takes out exactly those', function (): void {
        $columns = [];
        foreach (app(PersonDataMap::class)->rows() as $column => $row) {
            if ($row['export'] === MoneySection::KEY || str_contains($row['export'], 'words of the office about the payer')) {
                expect($row['implemented'])->toBeTrue($column);
                if (str_starts_with($row['erase'], 'anonymise:')) {
                    $columns[] = $column;
                }
            }
        }
        sort($columns);
        expect($columns)->toBe(['money_approvals.reason', 'money_differences.note', 'patient_dues.waive_reason', 'payments.hold_note', 'refund_requests.answer', 'refund_requests.reason', 'refunds.rule_snapshot',
            'settlement_rows.resolution_note', 'wallet_adjustments.reason', 'wallet_payouts.account_enc', 'wallet_payouts.account_name']);
    });
});
