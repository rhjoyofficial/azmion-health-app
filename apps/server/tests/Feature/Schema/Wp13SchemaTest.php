<?php

declare(strict_types=1);

use App\Core\Ledger\Book;
use App\Core\Ledger\ChartOfAccounts;
use App\Core\Ledger\EntryKind;
use App\Core\Ledger\JournalLine;
use App\Core\Ledger\LedgerAccounts;
use App\Core\Ledger\LedgerPoster;
use App\Models\User;
use App\Modules\Booking\Models\Booking;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Payments\Enums\DifferenceKind;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\Invoice;
use App\Modules\Payments\Models\InvoiceLine;
use App\Modules\Payments\Models\NightRun;
use App\Modules\Payments\Models\PatientDue;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Models\SettlementImport;
use Carbon\CarbonImmutable;
use Database\Factories\Payments\PatientDueFactory;
use Database\Seeders\Core\ChartOfAccountsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * The database rules of WP-13a's four migrations (plan-WP-13 "Database first"). First the honest money that the built schema
 * refused (G1 to G6, M4), then the new rules, then the way back. Deferred checks fire at COMMIT; RefreshDatabase never commits,
 * so they run with SET CONSTRAINTS ALL IMMEDIATE.
 */

/** Oldest first; a rollback takes them from the end. */
const WP13A_MIGRATIONS = [
    '2026_12_24_013000_extend_ledger_words',
    '2026_12_24_013005_extend_payments',
    '2026_12_24_013010_extend_refunds_dues_and_papers',
    '2026_12_24_013015_create_earnings_and_differences',
];

/** The doors in the guards came last and hold words of their own (MoneyDoorsTest), so they go first and come back last. */
const WP13A_DOORS = '2026_12_24_013016_add_doors_to_money_guards';

/** 13b and 13c stand on top, oldest first: a difference may be about a wallet payout, and so may a row of the bank's file. */
const WP13A_ON_TOP = ['2026_12_24_013020_create_wallet_payouts_and_holds', '2026_12_24_013025_guard_payouts_and_extend_bank_files'];

function wp13_down(): void
{
    foreach ([...array_reverse(WP13A_ON_TOP), WP13A_DOORS] as $name) {
        (require database_path("migrations/{$name}.php"))->down();
    }
    foreach (array_reverse(WP13A_MIGRATIONS) as $name) {
        (require database_path("migrations/{$name}.php"))->down();
    }
}

function wp13_up(): void
{
    foreach (WP13A_MIGRATIONS as $name) {
        (require database_path("migrations/{$name}.php"))->up();
    }
    foreach ([WP13A_DOORS, ...WP13A_ON_TOP] as $name) {
        (require database_path("migrations/{$name}.php"))->up();
    }
}

/** $write and then the checks of COMMIT; afterwards they are deferred again. */
function wp13_commit(Closure $write): mixed
{
    return DB::transaction(function () use ($write): mixed {
        $value = $write();
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');

        return $value;
    });
}

function wp13_accepts(Closure $write): void
{
    schemaAccepts(fn () => wp13_commit($write));
}

function wp13_refuses(Closure $write, string $message): void
{
    schemaRefuses(fn () => wp13_commit($write), $message);
}

/** @return array{0: Checkout, 1: Payment} a booking paid by card */
function wp13_paid(array $basket = []): array
{
    return wp13_commit(function () use ($basket): array {
        $checkout = Checkout::factory()->paid()->create($basket);

        return [$checkout, Payment::factory()->paid()->create(['checkout_id' => $checkout->id, 'amount_taka' => $checkout->total_taka])];
    });
}

/** @return array{0: Checkout, 1: Payment} a booking at the bank */
function wp13_at_bank(array $basket = []): array
{
    return wp13_commit(function () use ($basket): array {
        $checkout = Checkout::factory()->create($basket);
        $checkout->update(['status' => 'awaiting_payment']);

        return [$checkout, Payment::factory()->create(['checkout_id' => $checkout->id, 'amount_taka' => $checkout->total_taka])];
    });
}

function wp13_settle(Checkout $checkout, Payment $payment): void
{
    Payment::query()->whereKey($payment->id)->update(['status' => 'paid', 'paid_at' => now(), 'validated_at' => now()]);
    Checkout::query()->whereKey($checkout->id)->update(['status' => 'paid', 'money_paid_taka' => $checkout->total_taka]);
}

/** Money back into the wallet. The factory says where it came from: the payment when one is named, else the wallet. */
function wp13_to_wallet(Checkout $checkout, ?Payment $payment, int $taka, array $more = []): Refund
{
    return Refund::factory()->create(['checkout_id' => $checkout->id, 'payment_id' => $payment?->id, 'amount_taka' => $taka,
        'cash_taka' => 0, 'wallet_taka' => $taka, 'destination' => 'wallet', ...$more]);
}

function wp13_to_card(Checkout $checkout, Payment $payment, int $taka, array $more = []): Refund
{
    return Refund::factory()->create(['checkout_id' => $checkout->id, 'payment_id' => $payment->id, 'amount_taka' => $taka, 'cash_taka' => $taka, ...$more]);
}

/** @return array<string, mixed> an automatic reason with its cause */
function wp13_cause(string $reason): array
{
    return ['reason_code' => $reason, 'cause_ref' => (string) Str::uuid7(), 'fraction_bp' => 10000];
}

/**
 * The money came after the end of the basket, and the refund to the card failed.
 *
 * @return array{0: Checkout, 1: Payment, 2: array<string, mixed>}
 */
function wp13_late(?Checkout $checkout = null): array
{
    $checkout ??= Checkout::factory()->create(['status' => 'expired']);
    $payment = Payment::factory()->paid()->create(['checkout_id' => $checkout->id, 'amount_taka' => 400, 'late_after_hold' => true]);
    $cause = wp13_cause('hold_expired_paid');
    Refund::factory()->walkedTo('failed')->create(['checkout_id' => $checkout->id, 'payment_id' => $payment->id, 'amount_taka' => 400, 'cash_taka' => 400, ...$cause]);

    return [$checkout, $payment, $cause];
}

/** Raw rows of the new tables, past every model. */
function wp13_row(string $table, array $values): string
{
    return (string) DB::table($table)->insertGetId($values);
}

function wp13_user(array $values = []): string
{
    return (string) User::factory()->create($values)->id;
}

function wp13_approval(array $values = []): array
{
    return ['kind' => 'due_waiver', 'subject_id' => (string) Str::uuid7(), 'amount_taka' => 2000, 'reason' => 'the doctor asked for it',
        'payload_hash' => DB::raw("decode(repeat('ab', 32), 'hex')"), 'requested_by' => $values['requested_by'] ?? wp13_user(),
        'expires_at' => now()->addDays(7), ...$values];
}

/** An earning of 400 taka with its entry. */
function wp13_earning(array $values = []): array
{
    $booking = Booking::factory()->create();

    return ['doctor_id' => $values['doctor_id'] ?? Doctor::factory()->create()->id, 'kind' => 'consult', 'booking_id' => $booking->id,
        'share_taka' => 400, 'earned_at' => now(), 'posted_entry_id' => PatientDueFactory::sampleEntryId(EntryKind::FeeSplit), ...$values];
}

describe('honest money that the built schema refused', function (): void {
    it('G1: gives card money back into the wallet', function (): void {
        [$checkout, $payment] = wp13_paid();
        wp13_accepts(fn () => wp13_to_wallet($checkout, $payment, 500, wp13_cause('patient_cancel')));

        [$checkout, $payment] = wp13_paid();
        wp13_accepts(fn () => wp13_to_wallet($checkout, $payment, 100, wp13_cause('fee_difference')));
    });

    it('G1: looks at where the money came from, and never gives back more than came', function (): void {
        [$checkout, $payment] = wp13_paid();
        wp13_refuses(fn () => wp13_to_wallet($checkout, $payment, 600), 'more than the 500 taka paid');
        wp13_refuses(fn () => wp13_to_wallet($checkout, $payment, 500, ['destination' => 'original_method', 'from_payment_taka' => 0]), 'the 0 taka of wallet used');

        [$checkout, $payment] = wp13_paid(['wallet_used_taka' => 200, 'total_taka' => 300]);
        wp13_accepts(fn () => wp13_to_wallet($checkout, $payment, 250));
        wp13_refuses(fn () => wp13_to_card($checkout, $payment, 100), 'more than its 300 taka');
        wp13_refuses(fn () => wp13_to_wallet($checkout, null, 201), 'more than the 200 taka of wallet used');
        wp13_accepts(fn () => wp13_to_wallet($checkout, $payment, 250, ['from_payment_taka' => 50]));
    });

    it('G2: takes the money of the bank although a new due arose meanwhile', function (string $case): void {
        [$checkout, $payment] = wp13_at_bank();
        wp13_commit(fn () => PatientDue::factory()->create(['person_id' => $checkout->person_id]));
        if ($case === 'after the end') {
            Checkout::query()->whereKey($checkout->id)->update(['status' => 'expired']);
        }

        wp13_accepts(fn () => wp13_settle($checkout, $payment));
    })->with(['in time', 'after the end']);

    it('G2: asks for open dues where the money goes to the bank, and where a basket closes without it', function (): void {
        [$checkout, $payment] = wp13_at_bank();
        $payment->update(['status' => 'failed']);
        wp13_commit(fn () => PatientDue::factory()->create(['person_id' => $checkout->person_id]));
        wp13_refuses(fn () => Payment::factory()->create(['checkout_id' => $checkout->id]), 'leaves out the open due');

        $free = Checkout::factory()->create(['subtotal_taka' => 0, 'total_taka' => 0]);
        PatientDue::factory()->create(['person_id' => $free->person_id]);
        wp13_refuses(fn () => $free->update(['status' => 'free']), 'leaves out the open due');
    });

    it('G2: refuses a second basket while the first one holds the due and is not paid', function (string $how): void {
        [$first] = wp13_at_bank(['dues_added_taka' => 100, 'total_taka' => 600]);
        $due = PatientDue::factory()->create(['person_id' => $first->person_id, 'in_checkout_id' => $first->id]);
        $start = $how === 'at the bank' ? fn () => wp13_at_bank(['person_id' => $first->person_id])
            : fn () => Checkout::factory()->create(['person_id' => $first->person_id, 'subtotal_taka' => 0, 'total_taka' => 0])->update(['status' => 'free']);
        wp13_refuses($start, "leaves out the open due {$due->id}, which is in basket {$first->id}");

        // The first one is over and let it go: the second takes it along.
        $first->payments()->update(['status' => 'expired']);
        $first->update(['status' => 'expired']);
        $due->update(['in_checkout_id' => null]);
        wp13_refuses($start, 'which is in no basket');
        wp13_accepts(function () use ($first, $due): void {
            // One transaction, as StartPayment writes it: the checks of COMMIT come only when all of it stands.
            $second = Checkout::factory()->create(['person_id' => $first->person_id, 'dues_added_taka' => 100, 'total_taka' => 600]);
            $due->update(['in_checkout_id' => $second->id]);
            $second->update(['status' => 'awaiting_payment']);
            Payment::factory()->create(['checkout_id' => $second->id, 'amount_taka' => 600]);
        });
    })->with(['at the bank', 'without a bank']);

    it('G2: takes the money of the bank for the second basket although a due arose after it started', function (): void {
        [$first] = wp13_at_bank();
        [$second, $payment] = wp13_at_bank(['person_id' => $first->person_id]);
        wp13_commit(fn () => PatientDue::factory()->create(['person_id' => $first->person_id, 'in_checkout_id' => $first->id]));

        wp13_accepts(fn () => wp13_settle($second, $payment));
    });

    it('G2: takes a second payment under one number although a due is open, also one of a wrong amount', function (array $values): void {
        [$checkout] = wp13_paid();
        wp13_commit(fn () => PatientDue::factory()->create(['person_id' => $checkout->person_id]));

        wp13_accepts(fn () => Payment::factory()->create(['checkout_id' => $checkout->id, ...$values]));
    })->with([
        'held' => [['status' => 'on_hold', 'hold_reason' => 'amount', 'confirmed_paisa' => 49900]],
        'goes back' => [['status' => 'paid', 'paid_at' => '2027-01-15 06:00:00+00', 'late_after_hold' => true, 'unused_reason' => 'paid_twice']],
    ]);

    it('G3: holds a payment that a person must look at', function (): void {
        [$checkout, $payment] = wp13_at_bank();

        wp13_accepts(fn () => $payment->update(['status' => 'on_hold', 'hold_reason' => 'risk', 'confirmed_paisa' => 50000]));
        wp13_accepts(fn () => wp13_settle($checkout, $payment));
    });

    it('G4: puts late money into the wallet after the card did not take it back', function (): void {
        [$checkout, $payment, $cause] = wp13_late();
        wp13_accepts(fn () => wp13_to_wallet($checkout, $payment, 400, $cause));
        wp13_refuses(fn () => wp13_to_card($checkout, $payment, 400), 'more than its 400 taka');

        // Paid twice: 400 of wallet and 100 by card, then 400 more by card.
        [$paid] = wp13_paid(['wallet_used_taka' => 400, 'total_taka' => 100]);
        [$checkout, $payment, $cause] = wp13_late($paid);
        wp13_accepts(fn () => wp13_to_wallet($checkout, $payment, 400, $cause));
    });

    it('G4: keeps late money on the way to its card before a try has failed, and never more than came', function (): void {
        $checkout = Checkout::factory()->create(['status' => 'expired']);
        $payment = Payment::factory()->paid()->create(['checkout_id' => $checkout->id, 'amount_taka' => 400, 'late_after_hold' => true]);
        wp13_refuses(fn () => wp13_to_wallet($checkout, $payment, 400, wp13_cause('hold_expired_paid')), 'or the wallet after a failed try');

        [$checkout, $payment, $cause] = wp13_late();
        wp13_refuses(fn () => wp13_to_wallet($checkout, null, 400, $cause), 'more than the 0 taka paid');
        wp13_refuses(fn () => wp13_to_wallet($checkout, $payment, 500, $cause), 'more than its 400 taka');
    });

    it('G5: pays one debt back from two baskets, once from each', function (): void {
        [$first, $one] = wp13_paid();
        [$second, $two] = wp13_paid(['person_id' => $first->person_id, 'payer_user_id' => $first->payer_user_id,
            'purpose_type' => 'fee_difference', 'subtotal_taka' => 100, 'total_taka' => 100]);
        $cause = wp13_cause('doctor_no_show');

        wp13_accepts(function () use ($first, $one, $second, $two, $cause): void {
            wp13_to_card($first, $one, 250, $cause);
            wp13_to_card($second, $two, 100, $cause);
        });
        wp13_refuses(fn () => wp13_to_card($first, $one, 250, $cause), 'refunds_one_live_per_cause_unique');
    });

    it('G6: lets money leave our bank account before the first file of the bank was read', function (): void {
        (new ChartOfAccountsSeeder)->run();
        $accounts = app(LedgerAccounts::class);
        $wallet = $accounts->forOwner('2200-patient-wallet', 'user', (string) Str::uuid7());
        $post = fn (EntryKind $kind, array $lines) => app(LedgerPoster::class)->post(Book::MoneyBdt, $kind, 'sample', (string) Str::uuid7(), $lines);
        $post(EntryKind::WalletTopup, [JournalLine::debit($accounts->shared('5120-fee-difference-expense'), 300), JournalLine::credit($wallet, 300)]);

        wp13_accepts(fn () => $post(EntryKind::PayoutPaid, [JournalLine::debit($wallet, 300), JournalLine::credit($accounts->shared('1000-bank'), 300)]));
    });

    it('M4: closes a basket paid by the wallet as paid, never as free', function (): void {
        $walletOnly = ['wallet_used_taka' => 500, 'total_taka' => 0];

        wp13_refuses(fn () => Checkout::factory()->create([...$walletOnly, 'status' => 'free']), 'checkouts_free_no_wallet_check');
        $checkout = wp13_commit(fn () => Checkout::factory()->paid()->create($walletOnly));
        wp13_accepts(fn () => wp13_to_wallet($checkout, null, 500));
        wp13_refuses(fn () => wp13_to_wallet($checkout, null, 500), 'more than the 500 taka paid');
    });
});

describe('the ledger', function (): void {
    it('knows every kind of the code and no other', function (): void {
        foreach (EntryKind::cases() as $kind) {
            schemaAccepts(fn () => PatientDueFactory::sampleEntryId($kind === EntryKind::Correction ? EntryKind::Refund : $kind));
        }
        expect(array_map(fn (EntryKind $kind): string => $kind->value, EntryKind::cases()))->toContain('wallet_held', 'wallet_released',
            'payment_unused', 'refund_sent', 'shift_pay', 'wallet_adjusted', 'wallet_payout', 'wallet_payout_sent', 'wallet_payout_failed')
            ->and(ChartOfAccounts::codes())->toContain('2210-refunds-owed', '2220-patient-wallet-held', '5140-duty-hours', '5150-goodwill');
    });

    it('writes the time of the entry on each of its lines', function (): void {
        $accounts = app(LedgerAccounts::class);
        $doctor = fn (): string => $accounts->forOwner('2110-doctor-payable-available', 'doctor', (string) Str::uuid7());
        [$from, $to] = [$doctor(), $doctor()];
        $at = '2027-01-03 04:05:06.123456+00'; // text: a date bound by the query builder loses its microseconds
        $entry = app(LedgerPoster::class)->post(Book::MoneyBdt, EntryKind::Refund, 'sample', (string) Str::uuid7(),
            [JournalLine::debit($from, 5), JournalLine::credit($to, 5)], occurredAt: CarbonImmutable::parse($at));
        $line = fn (array $more = []): array => ['entry_id' => $entry->id, 'account_id' => $from, 'debit_amount' => 1, ...$more];

        expect(DB::table('journal_lines')->where('entry_id', $entry->id)->where('occurred_at', $at)->count())->toBe(2);
        // A line of older code comes without it.
        schemaAccepts(fn () => DB::table('journal_lines')->insert($line()));
        expect(DB::table('journal_lines')->where('entry_id', $entry->id)->where('occurred_at', $at)->count())->toBe(3);
        schemaRefuses(fn () => DB::table('journal_lines')->insert($line(['occurred_at' => '2027-01-04 00:00+00'])), 'a line has the time of its entry');
        schemaRefuses(fn () => DB::table('journal_lines')->where('entry_id', $entry->id)->update(['occurred_at' => $at]), 'append-only');
    });
});

describe('payments', function (): void {
    it('never releases more or less than the bank confirmed', function (): void {
        [$checkout, $payment] = wp13_at_bank();
        wp13_commit(fn () => $payment->update(['status' => 'on_hold', 'hold_reason' => 'amount', 'confirmed_paisa' => 1000]));

        wp13_refuses(fn () => wp13_settle($checkout, $payment), 'payments_confirmed_check');
        foreach ([['hold_reason' => null], ['hold_reason' => 'risk'], ['confirmed_paisa' => null]] as $trick) {
            wp13_refuses(fn () => $payment->refresh()->update(['status' => 'paid', 'paid_at' => now(), ...$trick]), 'never change');
        }
        $unused = ['status' => 'paid', 'paid_at' => now(), 'late_after_hold' => true, 'unused_reason' => 'held_refused'];
        wp13_refuses(fn () => $payment->refresh()->update($unused), 'payments_confirmed_check');
        wp13_accepts(fn () => $payment->refresh()->update([...$unused, 'amount_taka' => 10]));
        wp13_refuses(fn () => wp13_to_card($checkout, $payment, 500), 'more than its 10 taka');
        wp13_accepts(fn () => wp13_to_card($checkout, $payment, 10));
    });

    it('compares the confirmed sum of a payment that was never held', function (int $paisa, bool $good): void {
        [$checkout, $payment] = wp13_at_bank();
        $settle = function () use ($checkout, $payment, $paisa): void {
            Payment::query()->whereKey($payment->id)->update(['confirmed_paisa' => $paisa]);
            wp13_settle($checkout, $payment);
        };

        $good ? wp13_accepts($settle) : wp13_refuses($settle, 'payments_confirmed_check');
    })->with(['exactly' => [50000, true], 'ten taka' => [1000, false], 'ten taka too much' => [51000, false], 'one paisa less' => [49999, false]]);

    it('ends a held payment as paid or closed, and closed is the end', function (): void {
        [, $payment] = wp13_at_bank();
        wp13_refuses(fn () => $payment->update(['status' => 'on_hold', 'hold_reason' => 'amount']), 'payments_on_hold_check');
        wp13_refuses(fn () => $payment->refresh()->update(['status' => 'closed', 'hold_reason' => 'amount', 'confirmed_paisa' => 50]), 'becomes paid or closed');
        wp13_commit(fn () => $payment->refresh()->update(['status' => 'on_hold', 'hold_reason' => 'amount', 'confirmed_paisa' => 50]));
        foreach (['pending', 'failed'] as $status) {
            wp13_refuses(fn () => $payment->refresh()->update(['status' => $status]), 'becomes paid or closed');
        }
        wp13_refuses(fn () => $payment->refresh()->delete(), 'never deleted');
        wp13_accepts(fn () => $payment->refresh()->update(['status' => 'closed']));
        wp13_refuses(fn () => $payment->refresh()->update(['status' => 'on_hold']), 'closed is the end');
        wp13_refuses(fn () => $payment->refresh()->update(['status' => 'paid', 'paid_at' => now()]), 'closed is the end');
        wp13_refuses(fn () => $payment->refresh()->delete(), 'never deleted');
    });

    it('closes only what holds no whole taka and was not a risk', function (string $why, int $paisa): void {
        [, $payment] = wp13_at_bank();
        wp13_commit(fn () => $payment->update(['status' => 'on_hold', 'hold_reason' => $why, 'confirmed_paisa' => $paisa]));

        wp13_refuses(fn () => $payment->refresh()->update(['status' => 'closed']), 'payments_closed_check');
    })->with(['one taka' => ['amount', 100], 'a risk' => ['risk', 50]]);

    it('says why paid money was not used, exactly then, and keeps the word and the entry', function (): void {
        $checkout = Checkout::factory()->create(['status' => 'expired']);
        $late = ['checkout_id' => $checkout->id, 'late_after_hold' => true];
        schemaRefuses(fn () => Payment::factory()->paid()->create([...$late, 'unused_reason' => null]), 'payments_unused_pair_check');
        schemaRefuses(fn () => Payment::factory()->paid()->create(['unused_reason' => 'too_late']), 'payments_unused_pair_check');
        schemaRefuses(fn () => Payment::factory()->paid()->create([...$late, 'unused_reason' => 'bad_luck']), 'payments_unused_reason_check');
        $payment = Payment::factory()->paid()->create([...$late, 'unused_reason' => 'paid_twice']);
        $entry = fn (): string => PatientDueFactory::sampleEntryId(EntryKind::Refund);
        schemaRefuses(fn () => $payment->refresh()->update(['unused_reason' => 'too_late']), 'never change');
        schemaAccepts(fn () => $payment->refresh()->update(['unused_entry_id' => $entry()]));
        schemaRefuses(fn () => $payment->refresh()->update(['unused_entry_id' => $entry()]), 'never change');
        schemaRefuses(fn () => Payment::factory()->create(['unused_entry_id' => $entry()]), 'payments_unused_entry_check');
    });

    it('writes down on a paid payment when the bank last answered, and changes nothing else with it', function (string $status): void {
        [$checkout] = wp13_paid();
        $payment = Payment::factory()->paid()->create(['checkout_id' => $checkout->id, 'amount_taka' => 400, 'late_after_hold' => true, 'confirmed_paisa' => 40000]);
        $write = fn (array $values): Closure => fn () => DB::table('payments')->where('id', $payment->id)->update($values);
        foreach (['paid' => [], 'partially_refunded' => ['partially_refunded'], 'refunded' => ['partially_refunded', 'refunded']][$status] as $step) {
            $write(['status' => $step])();
        }

        schemaAccepts($write(['compared_at' => '2027-01-15 02:00+06']));
        schemaAccepts($write(['compared_at' => '2027-01-16 02:00+06']));
        expect(Payment::query()->findOrFail($payment->id)->compared_at?->toIso8601ZuluString())->toBe('2027-01-15T20:00:00Z');
        foreach ([['amount_taka' => 399], ['late_after_hold' => false], ['status' => 'failed'], ['tran_id' => 'TRN-OTHER'], ['confirmed_paisa' => 39999],
            ['unused_reason' => 'paid_twice'], ['gateway' => 'practice']] as $frozen) {
            schemaRefuses($write(['compared_at' => now(), ...$frozen]), "payment {$payment->id}");
        }
    })->with(['paid', 'partially_refunded', 'refunded']);

    it('has one open attempt per basket', function (): void {
        [$checkout, $payment] = wp13_at_bank();

        wp13_refuses(fn () => Payment::factory()->create(['checkout_id' => $checkout->id]), 'payments_one_open_attempt_unique');
        $payment->update(['status' => 'failed']);
        wp13_accepts(fn () => Payment::factory()->create(['checkout_id' => $checkout->id, 'status' => 'pending']));
    });

    it('keeps one money of a bank in one row, per payment company', function (): void {
        Payment::factory()->create(['gateway_bank_tran_id' => 'BANK-1']);

        schemaRefuses(fn () => Payment::factory()->create(['gateway_bank_tran_id' => 'BANK-1']), 'payments_gateway_bank_tran_id_unique');
        schemaAccepts(fn () => Payment::factory()->create(['gateway_bank_tran_id' => 'BANK-1', 'gateway' => 'practice']));
        schemaRefuses(fn () => Payment::factory()->create(['gateway' => 'other']), 'payments_gateway_check');
    });

    it('forgets the page of the bank when the attempt ends', function (): void {
        $payment = Payment::factory()->create(['page_address_enc' => 'secret']);

        schemaRefuses(fn () => $payment->update(['status' => 'failed']), 'payments_page_address_check');
        schemaAccepts(fn () => $payment->refresh()->update(['status' => 'failed', 'page_address_enc' => null]));
    });
});

describe('refunds', function (): void {
    it('walks with a number, and nothing is left to send at the end', function (): void {
        [$checkout, $payment] = wp13_paid();
        $refund = wp13_to_card($checkout, $payment, 200, ['base_taka' => 200, 'to_send_taka' => 200, 'gateway_refund_no' => null]);
        $write = fn (array $values): Closure => fn () => Refund::query()->whereKey($refund->id)->update($values);

        schemaAccepts($write(['status' => 'approved']));
        schemaRefuses($write(['status' => 'initiated']), 'refunds_gateway_no_check');
        schemaRefuses($write(['base_taka' => 100]), 'are frozen');
        schemaRefuses($write(['status' => 'initiated', 'gateway_refund_no' => str_repeat('R', 31)]), 'refunds_gateway_no_check');
        schemaAccepts($write(['status' => 'initiated', 'gateway_refund_no' => 'R-1']));
        schemaRefuses($write(['gateway_refund_no' => 'R-2']), 'are frozen');
        schemaRefuses($write(['status' => 'succeeded', 'completed_at' => now()]), 'refunds_to_send_check');
        schemaAccepts($write(['to_send_taka' => 100]));
        schemaRefuses($write(['to_send_taka' => 200]), 'only falls');
        schemaAccepts($write(['status' => 'succeeded', 'completed_at' => now(), 'to_send_taka' => 0]));
    });

    it('may put its sum on the way to the bank only when it is approved', function (): void {
        [$checkout, $payment] = wp13_paid();
        $refund = wp13_to_card($checkout, $payment, 200, ['to_send_taka' => 0]);

        schemaRefuses(fn () => $refund->update(['to_send_taka' => 201]), 'refunds_to_send_check');
        schemaAccepts(fn () => $refund->refresh()->update(['status' => 'approved', 'to_send_taka' => 200, 'debt_entry_id' => PatientDueFactory::sampleEntryId(EntryKind::Refund)]));
        schemaRefuses(fn () => $refund->refresh()->update(['debt_entry_id' => PatientDueFactory::sampleEntryId(EntryKind::Refund)]), 'are frozen');
    });

    it('has one follower per try and one row per number', function (): void {
        [$checkout, $payment] = wp13_paid();
        $try = wp13_to_card($checkout, $payment, 100, ['gateway_refund_no' => 'R-7']);
        $follower = fn () => wp13_to_card($checkout, $payment, 100, ['retry_of_id' => $try->id]);

        schemaAccepts($follower);
        schemaRefuses($follower, 'refunds_retry_of_unique');
        schemaRefuses(fn () => wp13_to_card($checkout, $payment, 1, ['gateway_refund_no' => 'R-7']), 'refunds_gateway_no_unique');
    });

    it('needs a second person when it says so, and never the one who gets the money', function (): void {
        [$checkout, $payment] = wp13_paid();
        [$ann, $ben] = [wp13_user(), wp13_user()];
        $refund = wp13_to_card($checkout, $payment, 100, ['second_person_needed' => true, 'requested_by' => $ann]);
        $write = fn (array $values): Closure => fn () => Refund::query()->whereKey($refund->id)->update($values);

        schemaRefuses($write(['status' => 'approved']), 'needs a second person');
        schemaRefuses($write(['status' => 'approved', 'approved_by' => $ann]), 'needs a second person');
        schemaRefuses($write(['status' => 'approved', 'approved_by' => $checkout->payer_user_id]), 'neither asks for nor approves');
        schemaRefuses($write(['second_person_needed' => false]), 'are frozen');
        schemaRefuses(fn () => wp13_to_card($checkout, $payment, 1, ['requested_by' => $checkout->payer_user_id]), 'neither asks for nor approves');
        schemaAccepts($write(['status' => 'approved', 'approved_by' => $ben]));
    });

    it('knows one person behind two logins by the phone', function (): void {
        [$checkout, $payment] = wp13_paid();
        $phone = '+8801712345678';
        $staff = (string) User::factory()->kind('staff')->withPhone($phone)->create()->id;
        schemaAccepts(fn () => wp13_to_card($checkout, $payment, 1, ['requested_by' => $staff]));
        DB::table('users')->where('id', $checkout->payer_user_id)->update([
            'phone_enc' => 'x', 'phone_hash' => DB::raw("(SELECT phone_hash FROM users WHERE id = '{$staff}')")]);

        schemaRefuses(fn () => wp13_to_card($checkout, $payment, 100, ['requested_by' => $staff]), 'neither asks for nor approves');
        schemaRefuses(fn () => wp13_row('money_approvals', wp13_approval(['beneficiary_user_id' => $checkout->payer_user_id, 'requested_by' => $staff])), 'three people');
    });

    it('keeps one open request for money back per basket', function (): void {
        [$checkout] = wp13_paid();
        $ask = fn (array $more = []): string => wp13_row('refund_requests', ['checkout_id' => $checkout->id, 'asked_by' => $checkout->payer_user_id,
            'for_user_id' => $checkout->payer_user_id, 'reason' => 'I could not hear the doctor', ...$more]);
        $id = $ask();

        schemaRefuses(fn () => $ask(), 'refund_requests_one_open_unique');
        schemaRefuses(fn () => DB::table('refund_requests')->where('id', $id)->update(['status' => 'answered']), 'refund_requests_answer_check');
        schemaAccepts(fn () => DB::table('refund_requests')->where('id', $id)->update(['status' => 'answered', 'answer' => 'The consult took place.']));
        schemaAccepts(fn () => $ask());
    });
});

describe('dues and baskets', function (): void {
    it('nets a due step by step, only while it is open and in no basket', function (): void {
        $due = PatientDue::factory()->create(['amount_taka' => 800]);

        schemaAccepts(fn () => $due->update(['netted_taka' => 500]));
        expect($due->refresh()->getAttribute('owed_taka'))->toBe(300);
        schemaRefuses(fn () => $due->refresh()->update(['netted_taka' => 400]), 'only grows');
        schemaRefuses(fn () => $due->refresh()->update(['netted_taka' => 801]), 'patient_dues_netted_check');
        schemaRefuses(fn () => $due->refresh()->update(['netted_taka' => 800]), 'patient_dues_netted_check');
        wp13_accepts(function () use ($due): void {
            $checkout = Checkout::factory()->create(['person_id' => $due->person_id, 'dues_added_taka' => 300, 'total_taka' => 800]);
            $payment = Payment::factory()->create(['checkout_id' => $checkout->id, 'amount_taka' => 800]);
            $due->refresh()->update(['status' => 'paid', 'paid_checkout_id' => $checkout->id]);
            wp13_settle($checkout, $payment);
        });

        [$checkout] = wp13_at_bank(['dues_added_taka' => 100, 'total_taka' => 600]);
        $held = PatientDue::factory()->create(['person_id' => $checkout->person_id, 'in_checkout_id' => $checkout->id]);
        schemaRefuses(fn () => $held->update(['netted_taka' => 100, 'status' => 'netted']), 'in no basket');
        schemaRefuses(fn () => PatientDue::factory()->create(['in_checkout_id' => $checkout->id]), 'patient_dues_in_checkout_foreign');
    });

    it('has one living basket per booking', function (): void {
        [$checkout] = wp13_at_bank();
        $again = fn () => Checkout::factory()->create(['purpose_id' => $checkout->purpose_id, 'person_id' => $checkout->person_id]);

        schemaRefuses($again, 'checkouts_one_living_basket_unique');
        $checkout->update(['status' => 'expired']);
        schemaAccepts($again);
        schemaRefuses(fn () => $checkout->refresh()->update(['status' => 'open']), 'checkouts_one_living_basket_unique');
    });

    it('names the due a line asks for, and only on a line of that kind', function (): void {
        $due = PatientDue::factory()->create();
        $checkout = Checkout::factory()->create();
        $line = fn (string $kind): Closure => fn () => DB::table('checkout_lines')->insert(['checkout_id' => $checkout->id, 'kind' => $kind,
            'description' => 'due', 'amount_taka' => 100, 'vat_class' => 'none', 'patient_due_id' => $due->id]);

        schemaAccepts($line('due'));
        schemaRefuses($line('doctor_service'), 'checkout_lines_due_check');
    });

    it('never opens a second basket for a booking that was settled as free', function (): void {
        $free = Checkout::factory()->create(['subtotal_taka' => 0, 'total_taka' => 0]);
        $free->update(['status' => 'free']);

        schemaRefuses(fn () => Checkout::factory()->create(['purpose_id' => $free->purpose_id, 'person_id' => $free->person_id]), 'checkouts_one_living_basket_unique');
    });

    it('takes the words of WP-16 on a booking that is owed money', function (string $reason): void {
        $booking = Booking::factory()->create(['status' => 'confirmed']);

        schemaAccepts(fn () => DB::table('bookings')->where('id', $booking->id)->update(['refund_bp' => 5000, 'refund_reason' => $reason, 'refund_decided_at' => now()]));
    })->with(['call_not_enough', 'consent_refused', 'call_not_started']);
});

describe('papers', function (): void {
    it('take the letters of the setting, and one shape of number', function (): void {
        schemaAccepts(fn () => Invoice::factory()->create(['number' => 'DRD-2027-000001']));
        foreach (['D-2027-000001', 'DORODIX-2027-000001', 'DRD-27-000001', 'DRD-2027-00001', 'drd-2027-000001'] as $number) {
            schemaRefuses(fn () => Invoice::factory()->create(['number' => $number]), 'invoices_number_series_check');
        }
    });

    it('never change once they are issued, only the PDF is filled in once', function (): void {
        $line = InvoiceLine::factory()->create();
        $paper = Invoice::query()->findOrFail($line->invoice_id);
        $file = fn (): string => (string) SettlementImport::factory()->create()->getAttribute('file_id');

        schemaRefuses(fn () => $paper->update(['total_taka' => 1]), 'is issued');
        schemaRefuses(fn () => $line->update(['amount_taka' => 1]), 'its lines never change');
        schemaRefuses(fn () => $line->refresh()->delete(), 'its lines never change');
        schemaAccepts(fn () => $paper->refresh()->update(['pdf_file_id' => $file()]));
        schemaRefuses(fn () => $paper->refresh()->update(['pdf_file_id' => $file()]), 'is issued');
        schemaRefuses(fn () => InvoiceLine::factory()->create(['invoice_id' => $paper->id, 'sort' => 9]), 'its lines never change');
    });

    it('have one receipt for a basket paid by the wallet alone', function (): void {
        $checkout = wp13_commit(fn () => Checkout::factory()->paid()->create(['wallet_used_taka' => 500, 'total_taka' => 0]));
        $receipt = fn () => Invoice::factory()->create(['checkout_id' => $checkout->id, 'payment_id' => null]);

        schemaAccepts($receipt);
        schemaRefuses($receipt, 'invoices_receipt_without_payment_unique');
    });
});

describe('two people', function (): void {
    it('refuses values outside the rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => wp13_row('money_approvals', wp13_approval($values)), $constraint);
    })->with([
        'kind' => [['kind' => 'gift'], 'money_approvals_kind_check'],
        'short reason' => [['reason' => 'because'], 'money_approvals_reason_check'],
        'a setting without its value' => [['kind' => 'setting_value'], 'money_approvals_payload_check'],
        'born approved' => [['status' => 'approved'], 'is asked for first'],
        'no time left' => [['expires_at' => '2020-01-01 00:00+00'], 'money_approvals_expires_check'],
    ]);

    it('keeps asker, approver and the one who gets the money apart', function (): void {
        [$ann, $ben, $payee] = [wp13_user(), wp13_user(), wp13_user()];
        $subject = (string) Str::uuid7();
        $id = wp13_row('money_approvals', wp13_approval(['requested_by' => $ann, 'beneficiary_user_id' => $payee, 'subject_id' => $subject]));
        $write = fn (array $values): Closure => fn () => DB::table('money_approvals')->where('id', $id)->update($values);

        schemaRefuses(fn () => wp13_row('money_approvals', wp13_approval(['subject_id' => $subject])), 'money_approvals_one_pending_unique');
        schemaRefuses(fn () => wp13_row('money_approvals', wp13_approval(['requested_by' => $ann, 'beneficiary_user_id' => $ann])), 'money_approvals');
        foreach ([$ann, $payee] as $wrong) {
            schemaRefuses($write(['status' => 'approved', 'decided_by' => $wrong]), 'three people');
        }
        schemaRefuses($write(['amount_taka' => 1]), 'is set once');
        schemaAccepts($write(['status' => 'approved', 'decided_by' => $ben]));
        schemaRefuses($write(['status' => 'refused']), 'never changes again');
        schemaRefuses(fn () => DB::table('money_approvals')->where('id', $id)->delete(), 'never deleted');
        schemaRefuses(fn () => DB::statement('TRUNCATE money_approvals'), 'never deleted');
    });

    it('lets the limit itself through only with an agreement about this value, and at once', function (): void {
        [$ann, $ben] = [wp13_user(), wp13_user()];
        $change = fn (int $value, array $more = []): bool => DB::table('setting_changes')->insert(['key' => 'money.two_person_threshold_taka',
            'scope_type' => 'global', 'new_value' => (string) $value, 'version' => 1, 'changed_by' => $ben, 'effective_from' => now(), 'changed_at' => now(), ...$more]);
        schemaRefuses(fn () => $change(9000), 'needs the agreement of a second person');
        $id = wp13_row('money_approvals', wp13_approval(['kind' => 'setting_value', 'requested_by' => $ann, 'amount_taka' => 9000,
            'payload' => json_encode(['key' => 'money.two_person_threshold_taka', 'value' => 9000])]));
        schemaRefuses(fn () => $change(9000), 'needs the agreement of a second person');
        DB::table('money_approvals')->where('id', $id)->update(['status' => 'approved', 'decided_by' => $ben]);

        schemaRefuses(fn () => $change(9001), 'needs the agreement of a second person');
        schemaRefuses(fn () => $change(9000, ['changed_by' => $ann]), 'needs the agreement of a second person');
        schemaRefuses(fn () => $change(9000, ['effective_from' => now()->addDay()]), 'never from a later day');
        schemaAccepts(fn () => $change(9000));
        // Any other setting goes on as before.
        schemaAccepts(fn () => $change(5, ['key' => 'payments.min_minutes_left']));
    });
});

describe('earnings, differences, nights', function (): void {
    it('refuses an earning outside the rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => wp13_row('doctor_earnings', wp13_earning($values)), $constraint);
    })->with([
        'kind' => [['kind' => 'gift'], 'doctor_earnings'],
        'a shift without a shift' => [['kind' => 'shift', 'booking_id' => null], 'doctor_earnings_subject_check'],
        'negative' => [['share_taka' => -1], 'doctor_earnings'],
        'more taken back than given' => [['clawed_back_taka' => 401], 'doctor_earnings_clawed_back_check'],
        'no entry' => [['posted_entry_id' => null], 'doctor_earnings_posted_check'],
    ]);

    it('keeps the share, and lets what is taken back only grow', function (): void {
        $row = wp13_earning();
        $id = wp13_row('doctor_earnings', $row);
        $write = fn (array $values): Closure => fn () => DB::table('doctor_earnings')->where('id', $id)->update($values);

        schemaRefuses(fn () => wp13_row('doctor_earnings', [...wp13_earning(), 'booking_id' => $row['booking_id']]), 'doctor_earnings_one_per_booking_unique');
        schemaAccepts($write(['clawed_back_taka' => 100, 'base_taka' => 125]));
        foreach ([['share_taka' => 500], ['clawed_back_taka' => 99], ['base_taka' => 124]] as $bad) {
            schemaRefuses($write($bad), 'the share never changes');
        }
        schemaAccepts($write(['released_at' => '2027-01-20 00:00+00', 'released_entry_id' => PatientDueFactory::sampleEntryId(EntryKind::EarningsReleased)]));
        schemaRefuses($write(['released_at' => null]), 'the share never changes');
        // A refund after the release still takes back.
        schemaAccepts($write(['clawed_back_taka' => 400]));
        schemaRefuses(fn () => DB::table('doctor_earnings')->where('id', $id)->delete(), 'never removed');
    });

    it('releases nothing without the entry of the release, unless nothing is left', function (): void {
        $entry = fn (): string => PatientDueFactory::sampleEntryId(EntryKind::EarningsReleased);
        $release = fn (string $id, array $more = []): Closure => fn () => DB::table('doctor_earnings')->where('id', $id)->update(['released_at' => '2027-01-20 00:00+00', ...$more]);

        $part = wp13_row('doctor_earnings', wp13_earning(['clawed_back_taka' => 399]));
        schemaRefuses($release($part), 'is released with its entry');
        schemaAccepts($release($part, ['released_entry_id' => $entry()]));
        $none = wp13_row('doctor_earnings', wp13_earning(['clawed_back_taka' => 400]));
        schemaAccepts($release($none));
        schemaRefuses(fn () => wp13_row('doctor_earnings', wp13_earning(['released_at' => '2027-01-20 00:00+00'])), 'is released with its entry');
    });

    it('ends the row of the first doctor of a pass with nothing left on it, and never releases it', function (): void {
        $row = wp13_earning();
        $id = wp13_row('doctor_earnings', $row);
        $write = fn (array $values): Closure => fn () => DB::table('doctor_earnings')->where('id', $id)->update($values);

        schemaRefuses($write(['ended_at' => '2027-01-16 00:00+00', 'clawed_back_taka' => 399]), 'went to another doctor');
        schemaAccepts($write(['ended_at' => '2027-01-16 00:00+00', 'clawed_back_taka' => 400]));
        schemaRefuses($write(['ended_at' => null]), 'the share never changes');
        schemaRefuses($write(['released_at' => '2027-01-20 00:00+00']), 'went to another doctor');
        schemaAccepts(fn () => wp13_row('doctor_earnings', [...wp13_earning(), 'booking_id' => $row['booking_id']]));

        // A share that is ready already belongs to its doctor: no pass after the release (decision 32).
        $ready = wp13_row('doctor_earnings', wp13_earning(['released_at' => '2027-01-20 00:00+00', 'released_entry_id' => PatientDueFactory::sampleEntryId(EntryKind::EarningsReleased)]));
        schemaRefuses(fn () => DB::table('doctor_earnings')->where('id', $ready)->update(['ended_at' => '2027-01-21 00:00+00', 'clawed_back_taka' => 400]), 'went to another doctor');
    });

    it('keeps one open difference per kind and subject, and closes it with a note', function (): void {
        $payment = Payment::factory()->create();
        $open = fn (array $more = []): string => wp13_row('money_differences', ['kind' => 'amount', 'payment_id' => $payment->id, 'found_at' => now(), 'last_seen_at' => now(), ...$more]);
        $id = $open();

        schemaRefuses(fn () => $open(), 'money_differences_one_open_unique');
        schemaRefuses(fn () => $open(['payment_id' => null]), 'money_differences_subject_check');
        schemaRefuses(fn () => $open(['kind' => 'odd']), 'money_differences_kind_check');
        schemaRefuses(fn () => DB::table('money_differences')->where('id', $id)->update(['status' => 'solved', 'solved_by' => wp13_user(), 'solved_at' => now(), 'note' => 'ok']), 'money_differences_solved_check');
        schemaAccepts(fn () => DB::table('money_differences')->where('id', $id)->update(['status' => 'gone', 'solved_at' => now()]));
        schemaAccepts(fn () => $open());
    });

    it('has a place for a paper whose lines do not add up, also one that names no payment', function (): void {
        [$paper, $other] = Invoice::factory()->count(2)->create()->all();
        $open = fn (array $more = []): string => wp13_row('money_differences', ['kind' => 'paper', 'invoice_id' => $paper->id, 'found_at' => now(), 'last_seen_at' => now(), ...$more]);
        $id = $open();

        schemaRefuses(fn () => $open(), 'money_differences_one_open_unique');
        schemaAccepts(fn () => $open(['invoice_id' => $other->id]));
        schemaRefuses(fn () => $open(['invoice_id' => null]), 'money_differences_subject_check');
        schemaRefuses(fn () => $open(['invoice_id' => (string) Str::uuid7()]), 'money_differences_invoice_id_foreign');
        DB::table('money_differences')->where('id', $id)->update(['status' => 'gone']);
        schemaAccepts(fn () => $open());
    });

    it('knows every kind of difference of the code', function (): void {
        $payment = Payment::factory()->create();
        foreach (DifferenceKind::cases() as $kind) {
            schemaAccepts(fn () => wp13_row('money_differences', ['kind' => $kind->value, 'payment_id' => $payment->id, 'found_at' => now(), 'last_seen_at' => now()]));
        }
        expect(array_column(DifferenceKind::cases(), 'value'))->toContain('paper');
    });

    it('has one row per night and part', function (): void {
        $night = ['night' => '2027-01-15', 'part' => 'payments', 'started_at' => now(), 'moved_at' => now()];
        wp13_row('night_runs', $night);

        schemaRefuses(fn () => wp13_row('night_runs', $night), 'night_runs_night_part_unique');
        schemaRefuses(fn () => wp13_row('night_runs', [...$night, 'part' => 'all']), 'night_runs_part_check');
        // The two halves of the payments, paid and not paid, each keep their own place.
        foreach (['paid', 'refunds', 'wallet_payouts', 'sums'] as $part) {
            schemaAccepts(fn () => wp13_row('night_runs', [...$night, 'part' => $part]));
        }
    });

    it('says who works on a night, where it stopped and how many the bank was not asked about', function (): void {
        $id = wp13_row('night_runs', ['night' => '2027-01-15', 'part' => 'payments', 'started_at' => now(), 'moved_at' => now()]);
        $row = fn (): object => DB::table('night_runs')->where('id', $id)->sole();
        $write = fn (array $values): Closure => fn () => DB::table('night_runs')->where('id', $id)->update($values);

        expect([$row()->busy_until, $row()->stopped_at_id, $row()->not_asked])->toBe([null, null, 0]);
        // A payment or a refund, whichever this part goes through, so no foreign key.
        schemaAccepts($write(['busy_until' => '2027-01-15 02:15+06', 'stopped_at_id' => (string) Str::uuid7(), 'not_asked' => 3]));
        schemaRefuses($write(['not_asked' => -1]), 'night_runs_not_asked_check');
        expect(NightRun::query()->findOrFail($id)->busy_until?->toIso8601ZuluString())->toBe('2027-01-14T20:15:00Z')
            ->and(NightRun::query()->findOrFail($id)->not_asked)->toBe(3);
    });
});

describe('the way back', function (): void {
    /** Rows of every ordinary state, as WP-12 and the sample data make them. */
    function wp13_ordinary_rows(): void
    {
        foreach (['failed', 'cancelled', 'expired', 'pending'] as $status) {
            Payment::factory()->create(['status' => $status]);
        }
        wp13_paid();
        foreach (['requested', 'approved', 'initiated', 'succeeded', 'failed', 'rejected'] as $status) {
            [$checkout, $payment] = wp13_paid();
            Refund::factory()->walkedTo($status)->create(['checkout_id' => $checkout->id, 'payment_id' => $payment->id,
                ...($status === 'succeeded' ? ['completed_at' => now()] : [])]);
        }
        wp13_late();
        PatientDue::factory()->create();
        PatientDue::factory()->create(['status' => 'waived', 'waived_by' => wp13_user(), 'waive_reason' => 'a mistake of ours']);
        Invoice::factory()->create();
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    }

    it('goes down, up and down again with rows, and fills what is new', function (): void {
        wp13_ordinary_rows();
        $lines = DB::table('journal_lines')->count();
        wp13_down();
        expect(Schema::hasColumn('payments', 'hold_reason'))->toBeFalse()
            ->and(Schema::hasColumn('payments', 'compared_at'))->toBeFalse()
            ->and(Schema::hasColumn('refunds', 'to_send_taka'))->toBeFalse()
            ->and(Schema::hasColumn('journal_lines', 'occurred_at'))->toBeFalse()
            ->and(Schema::hasTable('doctor_earnings'))->toBeFalse();

        wp13_up();
        expect(DB::table('journal_lines AS l')->join('journal_entries AS e', fn ($join) => $join->on('e.id', '=', 'l.entry_id')->on('e.occurred_at', '=', 'l.occurred_at'))->count())->toBe($lines)
            ->and($lines)->toBeGreaterThan(0)
            ->and(DB::table('refunds')->whereRaw("to_send_taka <> CASE WHEN status IN ('requested','approved','initiated') THEN cash_taka ELSE 0 END")->count())->toBe(0)
            ->and(DB::table('refunds')->where('status', 'initiated')->whereNull('gateway_refund_no')->count())->toBe(0)
            ->and(DB::table('payments')->where('late_after_hold', true)->value('unused_reason'))->toBe('too_late')
            // The guard was off for one statement. It is on again.
            ->and(DB::table('pg_trigger')->where('tgname', 'journal_lines_append_only')->value('tgenabled'))->toBe('O');
        schemaRefuses(fn () => DB::table('journal_lines')->update(['debit_amount' => 1]), 'append-only');
        wp13_down();
        wp13_up();
    });

    it('puts the built bodies back, word for word', function (): void {
        wp13_down();
        $squeeze = fn (string $text): string => (string) preg_replace('/\s+/', ' ', $text);
        $built = $squeeze(implode("\n", array_map(fn (string $name): string => (string) file_get_contents(database_path("migrations/{$name}.php")), [
            '2026_12_10_000700_create_core_ledger_tables', '2026_12_13_000900_create_fee_and_checkout_tables', '2026_12_13_000910_create_payment_tables'])));

        foreach (['payments_delete_guard', 'checkouts_settle_check', 'checkouts_assert_dues_paid', 'refunds_assert_covered', 'refunds_money_guard',
            'patient_dues_guard', 'ledger_balances_refuse_negative', 'journal_lines_same_transaction'] as $name) {
            $body = (string) DB::scalar('SELECT prosrc FROM pg_proc WHERE proname = ? AND pronamespace = current_schema()::regnamespace', [$name]);
            expect($built)->toContain($squeeze($body));
        }
        expect(DB::table('pg_proc')->whereIn('proname', ['payments_assert_can_go_back', 'payments_hold_guard', 'payments_open_dues_check', 'checkouts_assert_no_due_left_out',
            'patient_dues_netted_guard', 'refunds_new_columns_guard', 'refunds_two_people', 'users_same_person', 'invoices_frozen_guard', 'invoice_lines_frozen_guard',
            'money_approvals_guard', 'setting_changes_second_person', 'doctor_earnings_guard'])->count())->toBe(0);
        wp13_up();
    });

    it('refuses to go back over rows of the new words, says how many, and changes nothing', function (Closure $rows, string $words): void {
        $rows();
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

        // Each step asks the whole question for itself.
        foreach (WP13A_MIGRATIONS as $name) {
            schemaRefuses(fn () => (require database_path("migrations/{$name}.php"))->down(), "cannot go back: {$words}");
        }
        expect(Schema::hasColumn('payments', 'hold_reason'))->toBeTrue()->and(Schema::hasTable('night_runs'))->toBeTrue();
    })->with([
        'held' => [fn () => Payment::factory()->create(['status' => 'on_hold', 'hold_reason' => 'risk', 'confirmed_paisa' => 50000]), '1 payments on hold or closed; '],
        'practice bank' => [fn () => Payment::factory()->count(2)->create(['gateway' => 'practice']), '2 payments of the practice bank; '],
        'netted' => [fn () => PatientDue::factory()->create(['netted_taka' => 40]), '1 netted dues; '],
        'new reason' => [function (): void {
            [$checkout, $payment] = wp13_paid();
            wp13_to_card($checkout, $payment, 100, wp13_cause('office_cancel'));
        }, '1 refunds with a new reason; '],
        'card money in the wallet' => [function (): void {
            [$checkout, $payment] = wp13_paid();
            wp13_to_wallet($checkout, $payment, 100);
        }, '1 baskets with more wallet refunds than wallet used; '],
        'other letters' => [fn () => Invoice::factory()->create(['number' => 'DRD-2027-000001']), '1 papers with other letters than RCT, INV, CRN; '],
        'new kind' => [fn () => PatientDueFactory::sampleEntryId(EntryKind::from('refund_sent')), '1 entries of a new kind; '],
        'earning' => [fn () => wp13_row('doctor_earnings', wp13_earning()), '1 earnings of doctors; '],
        'second person' => [fn () => wp13_row('money_approvals', wp13_approval()), '1 requests for a second person; '],
    ]);
});
