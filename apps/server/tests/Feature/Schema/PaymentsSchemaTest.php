<?php

declare(strict_types=1);

use App\Core\Ledger\EntryKind;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Booking\Models\Booking;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\Speciality;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\CheckoutLine;
use App\Modules\Payments\Models\FeeSchedule;
use App\Modules\Payments\Models\Invoice;
use App\Modules\Payments\Models\InvoiceLine;
use App\Modules\Payments\Models\PatientDue;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentEvent;
use App\Modules\Payments\Models\PayoutItem;
use App\Modules\Payments\Models\PayoutRun;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Models\SettlementImport;
use App\Modules\Payments\Models\SettlementRow;
use App\Modules\Payments\Models\WithdrawalRequest;
use App\Modules\Perks\Models\LoyaltyTier;
use Carbon\CarbonImmutable;
use Database\Factories\Payments\PatientDueFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * M08 Payments (spec/02 section 9, plan-WP-04 decisions 3, 4, 8, 9 and review items R1, R2, R5, R6, R7, R9, LOW):
 * what the database itself refuses. Single-session proofs; the two-connection races (refund sum, open withdrawal)
 * are the lead's, in ConcurrencyTest.
 * Deferred checks (checkout settle, dues sum, run total) fire at COMMIT; RefreshDatabase never commits, so these
 * tests run them with SET CONSTRAINTS ALL IMMEDIATE (repo CLAUDE.md), after the setup rows are in place.
 */

function paymentsMissingId(): string
{
    return (string) Str::uuid7();
}

/** Runs every pending deferred check now, exactly as COMMIT would. */
function paymentsCommitChecks(): void
{
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
}

function paymentsRefusesAtCommit(Closure $write, string $message): void
{
    schemaRefuses(function () use ($write): void {
        $write();
        paymentsCommitChecks();
    }, $message);
}

/** Last step of a test: the deferred checks stay immediate afterwards. */
function paymentsAcceptsAtCommit(Closure $write): void
{
    schemaAccepts(function () use ($write): void {
        $write();
        paymentsCommitChecks();
    });
}

/** A checkout settled the way the database expects: paid, with one paid gateway payment of its total. */
function paymentsPaidCheckout(array $attributes = []): Checkout
{
    $checkout = Checkout::factory()->paid()->create($attributes);
    Payment::factory()->paid()->create(['checkout_id' => $checkout->id, 'amount_taka' => $checkout->total_taka]);

    return $checkout;
}

function paymentsCashRefund(Checkout $checkout, int $amount, array $attributes = []): Refund
{
    return Refund::factory()->create([
        'checkout_id' => $checkout->id,
        'payment_id' => Payment::query()->where('checkout_id', $checkout->id)->value('id'),
        'amount_taka' => $amount,
        'cash_taka' => $amount,
        ...$attributes,
    ]);
}

/** A cash refund walked to $status the legal way (it is created requested). */
function paymentsWalkedCashRefund(Checkout $checkout, int $amount, string $status, array $attributes = []): Refund
{
    return Refund::factory()->walkedTo($status)->create([
        'checkout_id' => $checkout->id,
        'payment_id' => Payment::query()->where('checkout_id', $checkout->id)->value('id'),
        'amount_taka' => $amount,
        'cash_taka' => $amount,
        ...$attributes,
    ]);
}

/** @return array<string, mixed> how an item ends: with its entry, and a paid one with its reference (013025) */
function paymentsItemEnds(string $status): array
{
    return $status === 'paid'
        ? ['status' => 'paid', 'reference' => 'BANK-123', 'journal_entry_id' => PatientDueFactory::sampleEntryId(EntryKind::PayoutPaid)]
        : ['status' => 'failed', 'journal_entry_id' => PatientDueFactory::sampleEntryId(EntryKind::PayoutFailed)];
}

function paymentsApprovedRun(): PayoutRun
{
    $run = PayoutRun::factory()->create();
    $run->update(['status' => 'approved', 'approved_by' => User::factory()->create()->id]);

    return $run;
}

describe('fee_schedules', function (): void {
    it('refuses values outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => FeeSchedule::factory()->create($values), $constraint);
    })->with([
        'booking kind' => [['booking_kind' => 'referral'], 'fee_schedules_booking_kind_check'],
        'mode' => [['mode' => 'chat'], 'fee_schedules_mode_check'],
        'negative fee' => [['fee_taka' => -1], 'fee_schedules_fee_taka_check'],
        'platform fee over 100%' => [['platform_fee_bp' => 10001], 'fee_schedules_platform_fee_bp_check'],
        'negative platform fee' => [['platform_fee_bp' => -1], 'fee_schedules_platform_fee_bp_check'],
        'ends when it starts' => [['valid_to' => '2026-01-01 00:00:00+00'], 'fee_schedules_valid_range_check'],
        'ends before it starts' => [['valid_to' => '2025-12-31 00:00:00+00'], 'fee_schedules_valid_range_check'],
    ]);

    it('accepts the edges of the rules', function (): void {
        schemaAccepts(fn () => FeeSchedule::factory()->create(['fee_taka' => 0, 'platform_fee_bp' => 0]));
        schemaAccepts(fn () => FeeSchedule::factory()->create(['platform_fee_bp' => 10000, 'valid_to' => '2026-01-01 00:00:01+00']));
    });

    it('refuses two prices for the same thing at the same time (EXCLUDE) and allows back-to-back periods', function (): void {
        $first = FeeSchedule::factory()->create(['valid_to' => '2026-07-01 00:00:00+00']);
        $same = ['speciality_id' => $first->speciality_id, 'booking_kind' => 'scheduled', 'mode' => 'video'];

        schemaRefuses(fn () => FeeSchedule::factory()->create([...$same, 'valid_from' => '2026-06-30 23:59:59+00']), 'fee_schedules_no_overlap');
        schemaRefuses(fn () => FeeSchedule::factory()->create([...$same, 'valid_from' => '2025-01-01 00:00:00+00', 'valid_to' => '2026-01-02 00:00:00+00']), 'fee_schedules_no_overlap');
        schemaAccepts(fn () => FeeSchedule::factory()->create([...$same, 'valid_from' => '2026-07-01 00:00:00+00']));
        schemaAccepts(fn () => FeeSchedule::factory()->create([...$same, 'valid_from' => '2025-01-01 00:00:00+00', 'valid_to' => '2026-01-01 00:00:00+00']));
        // Another mode or kind is another price.
        schemaAccepts(fn () => FeeSchedule::factory()->create([...$same, 'mode' => 'audio']));
        schemaAccepts(fn () => FeeSchedule::factory()->create([...$same, 'booking_kind' => 'instant']));
    });

    it('lets a doctor override sit over the speciality price, but not two overrides of one doctor at once', function (): void {
        $base = FeeSchedule::factory()->create();
        $doctor = Doctor::factory()->create();
        $override = ['speciality_id' => $base->speciality_id, 'doctor_id' => $doctor->id];

        schemaAccepts(fn () => FeeSchedule::factory()->create($override));
        schemaRefuses(fn () => FeeSchedule::factory()->create([...$override, 'valid_from' => '2026-05-01 00:00:00+00']), 'fee_schedules_no_overlap');
        schemaAccepts(fn () => FeeSchedule::factory()->create([...$override, 'doctor_id' => Doctor::factory()->create()->id]));
    });

    it('keeps the speciality, doctor and maker while a price points at them', function (): void {
        $fee = FeeSchedule::factory()->create(['doctor_id' => Doctor::factory()]);

        schemaRefuses(fn () => Speciality::query()->whereKey($fee->speciality_id)->delete(), 'fee_schedules_speciality_id_foreign');
        schemaRefuses(fn () => Doctor::query()->whereKey($fee->doctor_id)->delete(), 'fee_schedules_doctor_id_foreign');
        schemaRefuses(fn () => User::query()->whereKey($fee->created_by)->delete(), 'fee_schedules_created_by_foreign');
        schemaRefuses(fn () => FeeSchedule::factory()->create(['created_by' => paymentsMissingId()]), 'fee_schedules_created_by_foreign');
    });
});

describe('checkouts', function (): void {
    it('refuses values outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => Checkout::factory()->create($values), $constraint);
    })->with([
        'purpose type' => [['purpose_type' => 'gift'], 'checkouts_purpose_type_check'],
        'status' => [['status' => 'settled'], 'checkouts_status_check'],
        'money model' => [['money_model' => 'escrow'], 'checkouts_money_model_check'],
        'discount bearer' => [['discount_borne_by' => 'doctor'], 'checkouts_discount_borne_by_check'],
        'negative subtotal' => [['subtotal_taka' => -1, 'dues_added_taka' => 1, 'total_taka' => 0], 'checkouts_subtotal_taka_check'],
        'negative perk discount' => [['perk_discount_taka' => -1, 'total_taka' => 501], 'checkouts_perk_discount_taka_check'],
        'negative coupon discount' => [['coupon_discount_taka' => -1, 'total_taka' => 501], 'checkouts_coupon_discount_taka_check'],
        'negative token discount' => [['token_discount_taka' => -1, 'tokens_per_taka_snapshot' => 120, 'tokens_spent' => -120, 'total_taka' => 501], 'checkouts_token_discount_taka_check'],
        'negative wallet used' => [['wallet_used_taka' => -1, 'total_taka' => 501], 'checkouts_wallet_used_taka_check'],
        'negative entitlement discount' => [['entitlement_discount_taka' => -1, 'total_taka' => 501], 'checkouts_entitlement_discount_taka_check'],
        'negative loyalty discount' => [['loyalty_discount_taka' => -1, 'total_taka' => 501], 'checkouts_loyalty_discount_taka_check'],
        'negative dues added' => [['dues_added_taka' => -1, 'total_taka' => 499], 'checkouts_dues_added_taka_check'],
        'total that does not add up' => [['total_taka' => 499], 'checkouts_total_taka_check'],
        'negative total' => [['subtotal_taka' => 0, 'coupon_discount_taka' => 10, 'total_taka' => -10], 'checkouts_total_taka_check'],
        'tokens spent not discount x rate' => [['token_discount_taka' => 20, 'tokens_per_taka_snapshot' => 120, 'tokens_spent' => 2000, 'total_taka' => 480], 'checkouts_tokens_spent_check'],
        'tokens spent without a rate' => [['tokens_spent' => 5], 'checkouts_tokens_spent_check'],
        'token discount without a rate' => [['token_discount_taka' => 20, 'total_taka' => 480], 'checkouts_tokens_per_taka_check'],
        'zero rate' => [['tokens_per_taka_snapshot' => 0], 'checkouts_tokens_per_taka_positive_check'],
        'negative money paid' => [['money_paid_taka' => -1], 'checkouts_money_paid_taka_check'],
        'negative refunded' => [['refunded_taka' => -1], 'checkouts_refunded_taka_check'],
        'refunded more than paid' => [['money_paid_taka' => 100, 'refunded_taka' => 101], 'checkouts_refunded_taka_check'],
        'paid but money paid is not total + wallet' => [['status' => 'paid', 'money_paid_taka' => 400], 'checkouts_paid_amount_check'],
        // A checkout reaches refunded only from paid (round 1), so the insert is refused before the amount CHECK.
        'refunded but money paid is not total + wallet' => [['status' => 'refunded', 'money_paid_taka' => 0], 'is created refunded'],
        'free but not zero' => [['status' => 'free'], 'checkouts_free_total_check'],
    ]);

    // The arithmetic only: the coupon sum and the token redeem are checked at COMMIT (PerksSchemaTest, TokenBookTest),
    // and this basket names no coupon redemption or redeem entry, so it never commits as it stands (R23).
    it('accepts a full basket that adds up (spec/02 posting example, with a due)', function (): void {
        $tier = LoyaltyTier::factory()->create(['applies_to' => ['booking'], 'max_discount_taka' => 100]);
        $basket = Checkout::factory()->paid()->create([
            'subtotal_taka' => 538, 'dues_added_taka' => 100, 'perk_discount_taka' => 0, 'coupon_discount_taka' => 50,
            'token_discount_taka' => 20, 'tokens_per_taka_snapshot' => 120, 'tokens_spent' => 2400, 'wallet_used_taka' => 30,
            'entitlement_discount_taka' => 5, 'loyalty_discount_taka' => 3, 'loyalty_tier_id' => $tier->id, 'total_taka' => 530,
        ]);
        expect($basket->money_paid_taka)->toBe(560);
        schemaAccepts(fn () => Checkout::factory()->create(['status' => 'free', 'subtotal_taka' => 0, 'total_taka' => 0]));
        schemaRefuses(fn () => Checkout::factory()->create(['loyalty_tier_id' => paymentsMissingId()]), 'checkouts_loyalty_tier_id_foreign');
    });

    it('freezes a paid checkout: basket, money paid and the way back from paid', function (array $change): void {
        $checkout = paymentsPaidCheckout();

        schemaRefuses(fn () => $checkout->refresh()->update($change), 'checkout '.$checkout->id.' is paid');
    })->with([
        'money paid' => [['money_paid_taka' => 400, 'status' => 'paid']],
        'total' => [['total_taka' => 400, 'subtotal_taka' => 400, 'money_paid_taka' => 400]],
        'person' => [['person_id' => null]],
        'purpose' => [['purpose_id' => '01a26990-0000-7000-8000-000000000001']],
        'back to open' => [['status' => 'open']],
        'to free' => [['status' => 'free']],
        'to cancelled' => [['status' => 'cancelled']],
    ]);

    it('lets a paid checkout move only forward: paid -> partially_refunded -> refunded', function (): void {
        $checkout = paymentsPaidCheckout();

        schemaAccepts(fn () => $checkout->refresh()->update(['status' => 'partially_refunded', 'refunded_taka' => 100]));
        schemaRefuses(fn () => $checkout->refresh()->update(['status' => 'paid']), 'may not move to paid');
        schemaAccepts(fn () => $checkout->refresh()->update(['status' => 'refunded', 'refunded_taka' => 500]));
        schemaRefuses(fn () => $checkout->refresh()->update(['status' => 'partially_refunded']), 'may not move to partially_refunded');

        $other = paymentsPaidCheckout();
        schemaAccepts(fn () => $other->refresh()->update(['status' => 'refunded', 'refunded_taka' => 500]));
    });

    it('keeps the person and payer while a checkout points at them', function (): void {
        $checkout = Checkout::factory()->create();

        schemaRefuses(fn () => Person::query()->whereKey($checkout->person_id)->delete(), 'checkouts_person_id_foreign');
        schemaRefuses(fn () => Checkout::factory()->create(['payer_user_id' => paymentsMissingId()]), 'checkouts_payer_user_id_foreign');
    });
});

describe('checkout settle check at commit (plan R6)', function (): void {
    it('accepts a paid checkout whose paid gateway payments sum to the total', function (): void {
        $checkout = Checkout::factory()->create();
        Payment::factory()->paid()->create(['checkout_id' => $checkout->id, 'amount_taka' => 300]);
        Payment::factory()->paid()->create(['checkout_id' => $checkout->id, 'amount_taka' => 200]);
        // A failed attempt does not count.
        Payment::factory()->create(['checkout_id' => $checkout->id, 'status' => 'failed']);

        paymentsAcceptsAtCommit(fn () => $checkout->refresh()->update(['status' => 'paid', 'money_paid_taka' => 500]));
    });

    it('refuses a paid checkout whose payments do not sum to the total', function (string $case, int $sum): void {
        $checkout = Checkout::factory()->create();
        match ($case) {
            'none' => null,
            'too little' => Payment::factory()->paid()->create(['checkout_id' => $checkout->id, 'amount_taka' => 400]),
            'pending' => Payment::factory()->create(['checkout_id' => $checkout->id, 'status' => 'pending']),
            'late' => Payment::factory()->paid()->create(['checkout_id' => $checkout->id, 'late_after_hold' => true]),
        };

        paymentsRefusesAtCommit(
            fn () => $checkout->refresh()->update(['status' => 'paid', 'money_paid_taka' => 500]),
            "gateway payments sum to {$sum} taka, not the total 500 taka",
        );
    })->with([
        'no payment' => ['none', 0],
        'too little' => ['too little', 400],
        'only a pending payment' => ['pending', 0],
        'only a late payment after the hold (RT-09)' => ['late', 0],
    ]);

    it('refuses a checkout inserted as paid with no payment', function (): void {
        paymentsRefusesAtCommit(fn () => Checkout::factory()->paid()->create(), 'gateway payments sum to 0 taka');
    });

    it('counts wallet money outside the payments: card covers the total, wallet is extra', function (): void {
        $checkout = Checkout::factory()->create(['wallet_used_taka' => 30, 'total_taka' => 470]);
        Payment::factory()->paid()->create(['checkout_id' => $checkout->id, 'amount_taka' => 470]);

        paymentsAcceptsAtCommit(fn () => $checkout->refresh()->update(['status' => 'paid', 'money_paid_taka' => 500]));
    });

    it('refuses settling a checkout whose added dues were not paid in it', function (): void {
        $checkout = Checkout::factory()->create(['dues_added_taka' => 100, 'total_taka' => 600]);
        Payment::factory()->paid()->create(['checkout_id' => $checkout->id, 'amount_taka' => 600]);

        paymentsRefusesAtCommit(
            fn () => $checkout->refresh()->update(['status' => 'paid', 'money_paid_taka' => 600]),
            'added 100 taka of dues but the dues it paid sum to 0 taka',
        );
    });

    it('accepts settling a checkout that pays exactly its added dues', function (): void {
        $checkout = Checkout::factory()->create(['dues_added_taka' => 100, 'total_taka' => 600]);
        Payment::factory()->paid()->create(['checkout_id' => $checkout->id, 'amount_taka' => 600]);
        $due = PatientDue::factory()->create(['person_id' => $checkout->person_id]);

        paymentsAcceptsAtCommit(function () use ($checkout, $due): void {
            $due->update(['status' => 'paid', 'paid_checkout_id' => $checkout->id]);
            $checkout->update(['status' => 'paid', 'money_paid_taka' => 600]);
        });
    });

    it('refuses settling a checkout that paid a due it did not add', function (): void {
        $checkout = Checkout::factory()->create();
        Payment::factory()->paid()->create(['checkout_id' => $checkout->id]);
        $due = PatientDue::factory()->create(['person_id' => $checkout->person_id]);

        paymentsRefusesAtCommit(function () use ($checkout, $due): void {
            $due->update(['status' => 'paid', 'paid_checkout_id' => $checkout->id]);
            $checkout->update(['status' => 'paid', 'money_paid_taka' => 500]);
        }, 'added 0 taka of dues but the dues it paid sum to 100 taka');
    });

    it('asks for the open dues of a booking where the money goes to the bank, or where it closes without the bank (plan-WP-13 G2)', function (): void {
        $paid = Checkout::factory()->create();
        PatientDue::factory()->create(['person_id' => $paid->person_id]);
        $free = Checkout::factory()->create(['subtotal_taka' => 0, 'total_taka' => 0]);
        PatientDue::factory()->create(['person_id' => $free->person_id]);

        paymentsRefusesAtCommit(fn () => Payment::factory()->create(['checkout_id' => $paid->id]), 'leaves out the open due');
        paymentsRefusesAtCommit(fn () => $free->refresh()->update(['status' => 'free']), 'leaves out the open due');
    });

    it('lets a non-booking checkout settle while a due is open (the dues rule is for booking checkouts)', function (): void {
        $checkout = Checkout::factory()->create(['purpose_type' => 'package']);
        Payment::factory()->paid()->create(['checkout_id' => $checkout->id]);
        PatientDue::factory()->create(['person_id' => $checkout->person_id]);

        paymentsAcceptsAtCommit(fn () => $checkout->refresh()->update(['status' => 'paid', 'money_paid_taka' => 500]));
    });

    it('refuses a free checkout that took a gateway payment', function (): void {
        // Since round 1 the payment itself is refused: plain paid payments never pass the basket total (0 here).
        $checkout = Checkout::factory()->create(['subtotal_taka' => 0, 'total_taka' => 0]);

        schemaRefuses(fn () => Payment::factory()->paid()->create(['checkout_id' => $checkout->id]), 'past its total 0 taka');
    });

    it('refuses paying a due later into a checkout that is already settled (dues side re-check)', function (): void {
        $checkout = paymentsPaidCheckout(['purpose_type' => 'package']);
        $due = PatientDue::factory()->create(['person_id' => $checkout->person_id]);
        paymentsCommitChecks(); // the setup is consistent; from here on deferred checks fire at once

        schemaRefuses(
            fn () => $due->refresh()->update(['status' => 'paid', 'paid_checkout_id' => $checkout->id]),
            'added 0 taka of dues but the dues it paid sum to 100 taka',
        );
    });
});

describe('checkout_lines', function (): void {
    it('refuses values outside the rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => CheckoutLine::factory()->create($values), $constraint);
    })->with([
        'kind' => [['kind' => 'tip'], 'checkout_lines_kind_check'],
        'vat class' => [['vat_class' => 'zero'], 'checkout_lines_vat_class_check'],
        'payee type' => [['payee_type' => 'patient'], 'checkout_lines_payee_type_check'],
        'positive discount' => [['kind' => 'coupon_discount', 'amount_taka' => 50, 'payee_type' => null, 'payee_id' => null], 'checkout_lines_discount_sign_check'],
        'positive wallet line' => [['kind' => 'wallet', 'amount_taka' => 30, 'payee_type' => null, 'payee_id' => null], 'checkout_lines_discount_sign_check'],
        'negative charge' => [['amount_taka' => -500], 'checkout_lines_charge_sign_check'],
        'payee id without type' => [['payee_type' => null], 'checkout_lines_payee_pair_check'],
        'doctor payee without id' => [['payee_id' => null], 'checkout_lines_payee_pair_check'],
    ]);

    it('accepts discounts, a platform line without an id and a fee difference either way', function (): void {
        schemaAccepts(function (): void {
            CheckoutLine::factory()->create(['kind' => 'token_discount', 'amount_taka' => -20, 'payee_type' => null, 'payee_id' => null]);
            CheckoutLine::factory()->create(['kind' => 'platform_fee', 'amount_taka' => 38, 'vat_class' => 'taxable', 'payee_type' => 'platform', 'payee_id' => null]);
            CheckoutLine::factory()->create(['kind' => 'fee_difference', 'amount_taka' => -100]);
            CheckoutLine::factory()->create(['kind' => 'fee_difference', 'amount_taka' => 100]);
        });
    });

    it('goes with its checkout (CASCADE)', function (): void {
        $line = CheckoutLine::factory()->create();

        Checkout::query()->whereKey($line->checkout_id)->delete();

        expect(CheckoutLine::query()->whereKey($line->id)->exists())->toBeFalse();
    });
});

describe('payments', function (): void {
    it('refuses values outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => Payment::factory()->create($values), $constraint);
    })->with([
        'zero amount' => [['amount_taka' => 0], 'payments_amount_taka_check'],
        'currency' => [['currency' => 'USD'], 'payments_currency_check'],
        'gateway' => [['gateway' => 'bkash'], 'payments_gateway_check'],
        'status' => [['status' => 'settled'], 'payments_status_check'],
        'negative gateway fee' => [['gateway_fee_taka' => -1], 'payments_gateway_fee_taka_check'],
        'paid without paid_at' => [['status' => 'paid'], 'payments_paid_at_check'],
    ]);

    it('keeps one payment per gateway transaction and one per journal entry (R5)', function (): void {
        $payment = Payment::factory()->create(['journal_entry_id' => PatientDueFactory::sampleEntryId(EntryKind::CheckoutSettled)]);

        schemaRefuses(fn () => Payment::factory()->create(['tran_id' => $payment->tran_id]), 'payments_tran_id_unique');
        schemaRefuses(fn () => Payment::factory()->create(['journal_entry_id' => $payment->journal_entry_id]), 'payments_journal_entry_id_unique');
        schemaRefuses(fn () => Payment::factory()->create(['journal_entry_id' => paymentsMissingId()]), 'payments_journal_entry_id_foreign');
    });

    it('never changes its transaction id or checkout', function (): void {
        $payment = Payment::factory()->create();

        schemaRefuses(fn () => $payment->refresh()->update(['tran_id' => 'TRN-OTHER']), 'tran_id, checkout, gateway and currency never change');
        schemaRefuses(fn () => $payment->refresh()->update(['checkout_id' => Checkout::factory()->create()->id]), 'tran_id, checkout, gateway and currency never change');
    });

    it('freezes a paid payment and lets its status move only towards refunded', function (): void {
        $payment = Payment::factory()->paid()->create();

        schemaRefuses(fn () => $payment->refresh()->update(['amount_taka' => 400]), 'amount and late_after_hold are frozen');
        schemaRefuses(fn () => $payment->refresh()->update(['late_after_hold' => true]), 'amount and late_after_hold are frozen');
        schemaRefuses(fn () => $payment->refresh()->update(['status' => 'failed']), 'may not move to failed');
        schemaAccepts(fn () => $payment->refresh()->update(['status' => 'partially_refunded']));
        schemaRefuses(fn () => $payment->refresh()->update(['status' => 'paid']), 'may not move to paid');
        schemaAccepts(fn () => $payment->refresh()->update(['status' => 'refunded']));
        schemaRefuses(fn () => $payment->refresh()->update(['status' => 'partially_refunded']), 'may not move to partially_refunded');
    });

    it('lets an unpaid payment become paid (late IPN, RT-09) but never refunded without being paid', function (): void {
        $expired = Payment::factory()->create(['status' => 'expired']);
        $pending = Payment::factory()->create(['status' => 'pending']);

        schemaRefuses(fn () => $pending->refresh()->update(['status' => 'refunded']), 'was never paid');
        schemaRefuses(fn () => $pending->refresh()->update(['status' => 'partially_refunded']), 'was never paid');
        schemaAccepts(fn () => $expired->refresh()->update(['status' => 'paid', 'late_after_hold' => true, 'unused_reason' => 'too_late', 'paid_at' => CarbonImmutable::now()]));
    });

    it('keeps a checkout while a payment points at it (RESTRICT)', function (): void {
        $payment = Payment::factory()->create();

        schemaRefuses(fn () => Checkout::query()->whereKey($payment->checkout_id)->delete(), 'payments_checkout_id_foreign');
    });
});

describe('payment_events', function (): void {
    it('refuses an unknown source and takes an unmatched IPN', function (): void {
        schemaRefuses(fn () => PaymentEvent::factory()->create(['source' => 'email']), 'payment_events_source_check');
        schemaAccepts(fn () => PaymentEvent::factory()->create(['payment_id' => null, 'signature_ok' => false]));
    });

    it('is append-only: UPDATE, DELETE and TRUNCATE are refused by the database', function (): void {
        $event = PaymentEvent::factory()->create();

        schemaRefuses(fn () => DB::table('payment_events')->where('id', $event->id)->update(['source' => 'validation']), 'append-only table payment_events');
        schemaRefuses(fn () => DB::table('payment_events')->where('id', $event->id)->delete(), 'append-only table payment_events');
        schemaRefuses(fn () => DB::statement('TRUNCATE payment_events'), 'append-only table payment_events');
    });

    it('keeps the payment while an event points at it (RESTRICT)', function (): void {
        $event = PaymentEvent::factory()->create();

        schemaRefuses(fn () => Payment::query()->whereKey($event->payment_id)->delete(), 'payment_events_payment_id_foreign');
    });
});

describe('refunds', function (): void {
    it('refuses values outside the rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => Refund::factory()->create($values), $constraint);
    })->with([
        'zero amount' => [['amount_taka' => 0, 'cash_taka' => 0], 'refunds_amount_taka_check'],
        'negative cash' => [['cash_taka' => -1, 'wallet_taka' => 101], 'refunds_cash_taka_check'],
        // More cash than the refund itself: since plan-WP-13 the origin of the money says it first, by its name.
        'negative wallet' => [['wallet_taka' => -1, 'cash_taka' => 101], 'refunds_from_payment_check'],
        'parts do not add up' => [['wallet_taka' => 5], 'refunds_parts_check'],
        'zero fraction' => [['fraction_bp' => 0], 'refunds_fraction_bp_check'],
        'fraction over 100%' => [['fraction_bp' => 10001], 'refunds_fraction_bp_check'],
        'negative coupon released' => [['coupon_released_taka' => -1], 'refunds_coupon_released_taka_check'],
        'negative token released' => [['token_released_taka' => -1], 'refunds_token_released_taka_check'],
        'negative doctor clawback' => [['doctor_clawback_taka' => -1], 'refunds_doctor_clawback_taka_check'],
        'negative platform part' => [['platform_part_taka' => -1], 'refunds_platform_part_taka_check'],
        'clawback account' => [['clawback_account' => 'bank'], 'refunds_clawback_account_check'],
        'destination' => [['destination' => 'cash'], 'refunds_destination_check'],
        'reason' => [['reason_code' => 'goodwill', 'cause_ref' => '01a26990-0000-7000-8000-000000000001'], 'refunds_reason_code_check'],
        'status' => [['status' => 'done'], 'refunds_status_check'],
        'cash without a payment (R1)' => [['payment_id' => null], 'refunds_cash_needs_payment_check'],
        'cash into the wallet (R1)' => [['destination' => 'wallet'], 'refunds_wallet_no_cash_check'],
        'fee difference not to the wallet (R1)' => [['reason_code' => 'fee_difference', 'cause_ref' => '01a26990-0000-7000-8000-000000000001'], 'refunds_fee_difference_wallet_check'],
        'automatic reason without its cause (R7)' => [['reason_code' => 'doctor_no_show'], 'refunds_cause_ref_check'],
    ]);

    it('ties the payment to the refund checkout (composite FK, decision 4)', function (): void {
        $checkout = paymentsPaidCheckout();
        $otherPayment = Payment::factory()->paid()->create();

        schemaRefuses(fn () => Refund::factory()->create(['checkout_id' => $checkout->id, 'payment_id' => $otherPayment->id]), 'refunds_payment_checkout_foreign');
        schemaRefuses(fn () => Refund::factory()->create(['checkout_id' => $checkout->id, 'payment_id' => paymentsMissingId()]), 'refunds_payment_checkout_foreign');
    });

    it('takes requested_by and approved_by only from real users and clears them when a user is deleted', function (): void {
        schemaRefuses(fn () => Refund::factory()->create(['requested_by' => paymentsMissingId()]), 'refunds_requested_by_foreign');
        schemaRefuses(fn () => Refund::factory()->create(['approved_by' => paymentsMissingId()]), 'refunds_approved_by_foreign');

        $user = User::factory()->create();
        $refund = Refund::factory()->create(['requested_by' => $user->id]);
        $user->delete();

        expect($refund->fresh()?->requested_by)->toBeNull();
    });

    it('keeps one refund per journal entry (R5)', function (): void {
        $refund = Refund::factory()->create(['journal_entry_id' => PatientDueFactory::sampleEntryId(EntryKind::Refund)]);

        schemaRefuses(fn () => Refund::factory()->create(['journal_entry_id' => $refund->journal_entry_id]), 'refunds_journal_entry_id_unique');
    });
});

describe('refunds never return more than was paid (plan decision 8, R1)', function (): void {
    it('refuses a new refund that takes the live refunds past the money paid', function (): void {
        $checkout = paymentsPaidCheckout();
        paymentsCashRefund($checkout, 300);

        schemaRefuses(fn () => paymentsCashRefund($checkout, 201), 'would give back 501 taka, more than the 500 taka paid');
        schemaAccepts(fn () => paymentsCashRefund($checkout, 200));
    });

    it('refuses raising the amount of a requested refund past the money paid', function (): void {
        $checkout = paymentsPaidCheckout();
        $refund = paymentsCashRefund($checkout, 100);

        schemaRefuses(fn () => $refund->refresh()->update(['amount_taka' => 501, 'cash_taka' => 501, 'from_payment_taka' => 501]), 'more than the 500 taka paid');
        schemaAccepts(fn () => $refund->refresh()->update(['amount_taka' => 500, 'cash_taka' => 500, 'from_payment_taka' => 500]));
    });

    it('does not count failed or rejected refunds, and never revives them', function (): void {
        $checkout = paymentsPaidCheckout();
        $failed = paymentsWalkedCashRefund($checkout, 500, 'failed');
        $rejected = paymentsWalkedCashRefund($checkout, 500, 'rejected');

        schemaAccepts(fn () => paymentsCashRefund($checkout, 500));
        schemaRefuses(fn () => $failed->refresh()->update(['status' => 'requested']), 'may not move from failed to requested');
        schemaRefuses(fn () => $failed->refresh()->update(['status' => 'initiated']), 'may not move from failed to initiated');
        schemaRefuses(fn () => $rejected->refresh()->update(['status' => 'approved']), 'may not move from rejected to approved');
    });

    it('refuses moving a requested refund onto a checkout that cannot cover it', function (): void {
        $rich = paymentsPaidCheckout(['wallet_used_taka' => 100, 'total_taka' => 400]);
        $refund = Refund::factory()->create(['checkout_id' => $rich->id, 'payment_id' => null, 'cash_taka' => 0, 'wallet_taka' => 100, 'destination' => 'wallet']);
        $poor = paymentsPaidCheckout(['wallet_used_taka' => 50, 'total_taka' => 450]);

        schemaRefuses(fn () => $refund->refresh()->update(['checkout_id' => $poor->id]), 'more than the 50 taka of wallet used');
    });

    it('refuses lowering money_paid_taka or wallet_used_taka below the live refunds (checkout side)', function (): void {
        // An expired checkout (not paid, so its money columns may still change) with a plain payment: refunds of a
        // late_after_hold payment draw on that payment, not on the basket (round 2), so the payment here is not late.
        $checkout = Checkout::factory()->create(['status' => 'expired', 'wallet_used_taka' => 30, 'total_taka' => 470, 'money_paid_taka' => 500]);
        Payment::factory()->paid()->create(['checkout_id' => $checkout->id, 'amount_taka' => 470]);
        paymentsCashRefund($checkout, 400);
        Refund::factory()->create(['checkout_id' => $checkout->id, 'payment_id' => null, 'amount_taka' => 30, 'cash_taka' => 0,
            'wallet_taka' => 30, 'destination' => 'wallet']);

        schemaRefuses(fn () => $checkout->refresh()->update(['money_paid_taka' => 429]), 'would give back 430 taka, more than the 429 taka paid');
        schemaRefuses(fn () => $checkout->refresh()->update(['wallet_used_taka' => 29, 'total_taka' => 471]), 'more than the 29 taka of wallet used');
        schemaAccepts(fn () => $checkout->refresh()->update(['money_paid_taka' => 430]));
    });

    it('refuses cash back past the payment it comes from', function (): void {
        $checkout = Checkout::factory()->paid()->create();
        $big = Payment::factory()->paid()->create(['checkout_id' => $checkout->id, 'amount_taka' => 300]);
        $small = Payment::factory()->paid()->create(['checkout_id' => $checkout->id, 'amount_taka' => 200]);

        schemaRefuses(fn () => Refund::factory()->create(['checkout_id' => $checkout->id, 'payment_id' => $small->id, 'amount_taka' => 201, 'cash_taka' => 201]),
            'in cash, more than its 200 taka');
        schemaAccepts(fn () => Refund::factory()->create(['checkout_id' => $checkout->id, 'payment_id' => $small->id, 'amount_taka' => 200, 'cash_taka' => 200]));
        schemaAccepts(fn () => Refund::factory()->create(['checkout_id' => $checkout->id, 'payment_id' => $big->id, 'amount_taka' => 300, 'cash_taka' => 300]));
    });

    it('refuses cash back on a payment that was never paid', function (string $status): void {
        $checkout = paymentsPaidCheckout();
        $unpaid = Payment::factory()->create(['checkout_id' => $checkout->id, 'status' => $status]);

        schemaRefuses(fn () => Refund::factory()->create(['checkout_id' => $checkout->id, 'payment_id' => $unpaid->id]),
            "which is {$status} (not paid)");
    })->with(['failed', 'pending', 'initiated', 'cancelled', 'expired']);

    it('allows cash back on a partially refunded payment', function (): void {
        $checkout = paymentsPaidCheckout();
        Payment::query()->where('checkout_id', $checkout->id)->update(['status' => 'partially_refunded']);

        schemaAccepts(fn () => paymentsCashRefund($checkout, 100));
    });

    it('refuses putting more back in the wallet than the wallet paid', function (): void {
        $checkout = paymentsPaidCheckout(['wallet_used_taka' => 30, 'total_taka' => 470]);
        $wallet = ['checkout_id' => $checkout->id, 'payment_id' => null, 'cash_taka' => 0, 'destination' => 'wallet'];

        schemaRefuses(fn () => Refund::factory()->create([...$wallet, 'amount_taka' => 31, 'wallet_taka' => 31]), 'more than the 30 taka of wallet used');
        schemaAccepts(fn () => Refund::factory()->create([...$wallet, 'amount_taka' => 30, 'wallet_taka' => 30]));
        schemaRefuses(fn () => Refund::factory()->create([...$wallet, 'amount_taka' => 1, 'wallet_taka' => 1]), 'more than the 30 taka of wallet used');
    });
});

describe('refund causes (plan R7)', function (): void {
    it('refuses the same automatic cause twice while live on one checkout; another basket of the same debt has its own row (plan-WP-13 G5)', function (string $reason): void {
        $cause = paymentsMissingId();
        $first = paymentsCashRefund(paymentsPaidCheckout(), 100, ['reason_code' => $reason, 'cause_ref' => $cause]);

        schemaRefuses(fn () => paymentsCashRefund(Checkout::query()->findOrFail($first->checkout_id), 100, ['reason_code' => $reason, 'cause_ref' => $cause]),
            'refunds_one_live_per_cause_unique');
        schemaAccepts(fn () => paymentsCashRefund(paymentsPaidCheckout(), 100, ['reason_code' => $reason, 'cause_ref' => $cause]));
    })->with(['doctor_no_show', 'hold_expired_paid', 'call_not_enough', 'consent_refused']);

    it('lets human reasons repeat, with or without a cause', function (string $reason): void {
        $checkout = paymentsPaidCheckout();
        $cause = paymentsMissingId();

        schemaAccepts(function () use ($checkout, $reason, $cause): void {
            paymentsCashRefund($checkout, 100, ['reason_code' => $reason]);
            paymentsCashRefund($checkout, 100, ['reason_code' => $reason]);
            paymentsCashRefund($checkout, 100, ['reason_code' => $reason, 'cause_ref' => $cause]);
            paymentsCashRefund($checkout, 100, ['reason_code' => $reason, 'cause_ref' => $cause]);
        });
    })->with(['complaint', 'admin']);

    it('allows a new row for a cause whose refund failed or was rejected', function (string $endStatus): void {
        $checkout = paymentsPaidCheckout();
        $cause = paymentsMissingId();
        paymentsWalkedCashRefund($checkout, 500, $endStatus, ['reason_code' => 'doctor_no_show', 'cause_ref' => $cause]);

        schemaAccepts(fn () => paymentsCashRefund($checkout, 500, ['reason_code' => 'doctor_no_show', 'cause_ref' => $cause]));
    })->with(['failed', 'rejected']);

    it('keeps different reasons for one cause apart', function (): void {
        $checkout = paymentsPaidCheckout();
        $cause = paymentsMissingId();

        schemaAccepts(function () use ($checkout, $cause): void {
            paymentsCashRefund($checkout, 100, ['reason_code' => 'doctor_no_show', 'cause_ref' => $cause]);
            paymentsCashRefund($checkout, 100, ['reason_code' => 'unable_to_complete', 'cause_ref' => $cause]);
        });
    });
});

describe('refund status machine and freeze (plan R1)', function (): void {
    it('refuses succeeded without completed_at', function (): void {
        schemaRefuses(fn () => Refund::factory()->walkedTo('succeeded')->create(), 'refunds_completed_at_check');
    });

    it('allows only the forward moves', function (string $from, string $to): void {
        $refund = Refund::factory()->walkedTo($from)->create();

        schemaAccepts(fn () => $refund->refresh()->update(['status' => $to, 'completed_at' => $to === 'succeeded' ? CarbonImmutable::now() : null]));
    })->with([
        ['requested', 'approved'],
        ['requested', 'rejected'],
        ['approved', 'initiated'],
        ['approved', 'rejected'],
        ['initiated', 'succeeded'],
        ['initiated', 'failed'],
    ]);

    it('refuses every other move', function (string $from, string $to): void {
        $refund = Refund::factory()->walkedTo($from)->create(['completed_at' => $from === 'succeeded' ? CarbonImmutable::now() : null]);

        schemaRefuses(fn () => $refund->refresh()->update(['status' => $to, 'completed_at' => CarbonImmutable::now()]), "may not move from {$from} to {$to}");
    })->with([
        ['requested', 'initiated'],
        ['requested', 'succeeded'],
        ['requested', 'failed'],
        ['approved', 'succeeded'],
        ['approved', 'requested'],
        ['initiated', 'rejected'],
        ['initiated', 'approved'],
        ['succeeded', 'failed'],
        ['succeeded', 'requested'],
        ['failed', 'succeeded'],
        ['rejected', 'requested'],
    ]);

    it('freezes amounts, destination, payment, checkout and cause once the refund left requested', function (array $change): void {
        $refund = Refund::factory()->walkedTo('approved')->create();

        schemaRefuses(fn () => $refund->refresh()->update($change), 'are frozen');
    })->with([
        'amount' => [['amount_taka' => 50, 'cash_taka' => 50]],
        'fraction' => [['fraction_bp' => 1000]],
        'clawback' => [['doctor_clawback_taka' => 10]],
        'coupon released' => [['coupon_released_taka' => 1]],
        'token released' => [['token_released_taka' => 1]],
        'platform part' => [['platform_part_taka' => 1]],
        'clawback account' => [['clawback_account' => 'available']],
        'destination' => [['destination' => 'wallet', 'cash_taka' => 0, 'wallet_taka' => 100]],
        'payment' => [['payment_id' => null, 'cash_taka' => 0, 'wallet_taka' => 100]],
        'reason' => [['reason_code' => 'complaint']],
        'cause' => [['cause_ref' => '01a26990-0000-7000-8000-000000000001']],
    ]);

    it('still lets a requested refund be corrected, and an approved one record its gateway progress', function (): void {
        $refund = Refund::factory()->create();

        schemaAccepts(fn () => $refund->refresh()->update(['amount_taka' => 50, 'cash_taka' => 50, 'from_payment_taka' => 50, 'fraction_bp' => 1000]));
        schemaAccepts(fn () => $refund->refresh()->update(['status' => 'approved', 'approved_by' => User::factory()->create()->id]));
        schemaAccepts(fn () => $refund->refresh()->update(['status' => 'initiated', 'gateway_refund_ref' => 'SSL-REF-1']));
    });

    it('never deletes a refund that moved money, and refuses TRUNCATE', function (): void {
        $initiated = Refund::factory()->walkedTo('initiated')->create();
        $succeeded = Refund::factory()->walkedTo('succeeded')->create(['completed_at' => CarbonImmutable::now()]);
        $requested = Refund::factory()->create();

        schemaRefuses(fn () => $initiated->delete(), 'it moved money and is never deleted');
        schemaRefuses(fn () => $succeeded->delete(), 'it moved money and is never deleted');
        schemaAccepts(fn () => $requested->delete());
        // Plain TRUNCATE is refused by PostgreSQL's FK rule (invoices reference refunds); CASCADE reaches the trigger.
        schemaRefuses(fn () => DB::statement('TRUNCATE refunds'), 'cannot truncate a table referenced in a foreign key constraint');
        schemaRefuses(fn () => DB::statement('TRUNCATE refunds CASCADE'), 'refunds: TRUNCATE refused');
    });

    it('keeps a checkout while a refund points at it (RESTRICT)', function (): void {
        // A wallet-only refund, so no payment row holds the checkout as well.
        $checkout = Checkout::factory()->create(['status' => 'expired', 'wallet_used_taka' => 100, 'total_taka' => 400, 'money_paid_taka' => 100]);
        Refund::factory()->create(['checkout_id' => $checkout->id, 'payment_id' => null, 'cash_taka' => 0, 'wallet_taka' => 100, 'destination' => 'wallet']);

        schemaRefuses(fn () => DB::table('checkouts')->where('id', $checkout->id)->delete(), 'refunds_checkout_id_foreign');
    });
});

describe('patient_dues', function (): void {
    it('refuses values outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => PatientDue::factory()->create($values), $constraint);
    })->with([
        'zero amount' => [['amount_taka' => 0], 'patient_dues_amount_taka_check'],
        'status' => [['status' => 'cleared'], 'patient_dues_status_check'],
        'paid without a checkout' => [['status' => 'paid'], 'patient_dues_paid_checkout_check'],
        'waived without who and why' => [['status' => 'waived'], 'patient_dues_waived_check'],
        'waived with a short reason' => [['status' => 'waived', 'waive_reason' => 'ok'], 'patient_dues_waived_check'],
    ]);

    it('is paid only in a checkout of the same person (composite FK, R6)', function (): void {
        $due = PatientDue::factory()->create();
        $foreign = Checkout::factory()->create();
        $own = Checkout::factory()->create(['person_id' => $due->person_id]);

        schemaRefuses(fn () => $due->refresh()->update(['status' => 'paid', 'paid_checkout_id' => $foreign->id]), 'patient_dues_paid_checkout_foreign');
        schemaAccepts(fn () => $due->refresh()->update(['status' => 'paid', 'paid_checkout_id' => $own->id]));
    });

    it('keeps one due per intervention and one due per journal entry (R5)', function (): void {
        $due = PatientDue::factory()->create();
        $entry = PatientDueFactory::sampleEntryId(EntryKind::DueSettled);

        schemaRefuses(fn () => PatientDue::factory()->create(['booking_intervention_id' => $due->booking_intervention_id]), 'patient_dues_booking_intervention_id_unique');
        schemaRefuses(fn () => PatientDue::factory()->create(['raised_entry_id' => $due->raised_entry_id]), 'patient_dues_raised_entry_id_unique');
        schemaRefuses(fn () => $due->refresh()->update(['settled_entry_id' => $due->raised_entry_id]), 'patient_dues_two_entries_check');
        schemaAccepts(fn () => $due->refresh()->update(['settled_entry_id' => $entry]));
        schemaRefuses(fn () => PatientDue::factory()->create(['settled_entry_id' => $entry]), 'patient_dues_settled_entry_id_unique');
        schemaRefuses(fn () => PatientDue::factory()->create(['raised_entry_id' => paymentsMissingId()]), 'patient_dues_raised_entry_id_foreign');
    });

    it('moves only open -> paid | waived, and never changes who, what or how much', function (): void {
        $paid = PatientDue::factory()->create();
        $checkout = Checkout::factory()->create(['person_id' => $paid->person_id]);
        $paid->update(['status' => 'paid', 'paid_checkout_id' => $checkout->id]);
        $waived = PatientDue::factory()->create();
        $waived->update(['status' => 'waived', 'waived_by' => User::factory()->create()->id, 'waive_reason' => 'goodwill gesture']);
        $open = PatientDue::factory()->create();

        schemaRefuses(fn () => $paid->refresh()->update(['status' => 'open']), 'may not move from paid to open');
        schemaRefuses(fn () => $paid->refresh()->update(['status' => 'waived', 'waived_by' => User::factory()->create()->id, 'waive_reason' => 'changed mind']), 'may not move from paid to waived');
        schemaRefuses(fn () => $waived->refresh()->update(['status' => 'open']), 'may not move from waived to open');
        schemaRefuses(fn () => $paid->refresh()->update(['paid_checkout_id' => Checkout::factory()->create(['person_id' => $paid->person_id])->id]), 'the checkout that paid it never changes');
        schemaRefuses(fn () => $open->refresh()->update(['amount_taka' => 50]), 'never change');
        schemaRefuses(fn () => $open->refresh()->update(['booking_intervention_id' => paymentsMissingId()]), 'never change');
    });

    it('keeps the person, payer and booking while a due points at them (RESTRICT)', function (): void {
        $due = PatientDue::factory()->create();

        schemaRefuses(fn () => Booking::query()->whereKey($due->booking_id)->delete(), 'patient_dues_booking_id_foreign');
        schemaRefuses(fn () => PatientDue::factory()->create(['payer_user_id' => paymentsMissingId()]), 'patient_dues_payer_user_id_foreign');
        schemaRefuses(fn () => PatientDue::factory()->create(['person_id' => paymentsMissingId(), 'booking_id' => $due->booking_id,
            'payer_user_id' => $due->payer_user_id]), 'patient_dues_person_id_foreign');
    });

    it('refuses a waiver without a reason even when the waiver is named (spec CHECK read NULL-safe)', function (): void {
        $due = PatientDue::factory()->create();
        $waiver = User::factory()->create()->id;

        schemaRefuses(fn () => $due->refresh()->update(['status' => 'waived', 'waived_by' => $waiver]), 'patient_dues_waived_check');
        schemaRefuses(fn () => $due->refresh()->update(['status' => 'waived', 'waived_by' => $waiver, 'waive_reason' => 'four']), 'patient_dues_waived_check');
        schemaAccepts(fn () => $due->refresh()->update(['status' => 'waived', 'waived_by' => $waiver, 'waive_reason' => 'first visit']));
    });
});

describe('invoices and invoice numbers', function (): void {
    it('refuses values outside the rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => Invoice::factory()->create($values), $constraint);
    })->with([
        'kind' => [['kind' => 'bill'], 'invoices_kind_check'],
        'negative total' => [['total_taka' => -1], 'invoices_total_taka_check'],
        'credit note without a refund' => [['kind' => 'credit_note', 'number' => 'CRN-2026-000001'], 'invoices_credit_note_refund_check'],
        'number of no series' => [['number' => 'RCT-26-1'], 'invoices_number_series_check'],
    ]);

    it('keeps numbers unique, one receipt and one invoice per payment, one credit note per refund', function (): void {
        $receipt = Invoice::factory()->create();
        $refund = paymentsCashRefund(Checkout::query()->findOrFail($receipt->checkout_id), 100);
        $note = ['kind' => 'credit_note', 'checkout_id' => $receipt->checkout_id, 'payment_id' => null, 'refund_id' => $refund->id];

        schemaRefuses(fn () => Invoice::factory()->create(['number' => $receipt->number]), 'invoices_number_unique');
        schemaRefuses(fn () => Invoice::factory()->create(['checkout_id' => $receipt->checkout_id, 'payment_id' => $receipt->payment_id]), 'invoices_payment_kind_unique');
        schemaAccepts(fn () => Invoice::factory()->create(['kind' => 'invoice', 'number' => 'INV-2026-000001', 'checkout_id' => $receipt->checkout_id, 'payment_id' => $receipt->payment_id]));
        schemaAccepts(fn () => Invoice::factory()->create([...$note, 'number' => 'CRN-2026-000001']));
        schemaRefuses(fn () => Invoice::factory()->create([...$note, 'number' => 'CRN-2026-000002']), 'invoices_refund_credit_note_unique');
    });

    it('ties payment, refund and person to the invoice checkout (composite FKs, decision 4 and R9)', function (): void {
        $checkout = paymentsPaidCheckout();
        $otherRefund = Refund::factory()->create();

        schemaRefuses(fn () => Invoice::factory()->create(['checkout_id' => $checkout->id, 'payment_id' => Payment::factory()->paid()->create()->id]), 'invoices_payment_checkout_foreign');
        schemaRefuses(fn () => Invoice::factory()->create(['checkout_id' => $checkout->id, 'person_id' => Person::factory()->create()->id]), 'invoices_checkout_person_foreign');
        schemaRefuses(fn () => Invoice::factory()->create(['kind' => 'credit_note', 'number' => 'CRN-2026-000009', 'checkout_id' => $checkout->id,
            'payment_id' => null, 'refund_id' => $otherRefund->id]), 'invoices_refund_checkout_foreign');
        schemaRefuses(fn () => Invoice::factory()->create(['pdf_file_id' => paymentsMissingId()]), 'invoices_pdf_file_id_foreign');
    });

    it('keeps lines with their invoice (CASCADE) and checks their VAT class', function (): void {
        $line = InvoiceLine::factory()->create();

        schemaRefuses(fn () => InvoiceLine::factory()->create(['vat_class' => 'zero']), 'invoice_lines_vat_class_check');
        schemaAccepts(fn () => InvoiceLine::factory()->create(['invoice_id' => $line->invoice_id, 'amount_taka' => -50, 'sort' => 2]));
        Invoice::query()->whereKey($line->invoice_id)->delete();
        expect(InvoiceLine::query()->where('invoice_id', $line->invoice_id)->count())->toBe(0);
    });

    it('keeps each number series gap-free: the counter only moves up by one and is never removed (decision 9)', function (): void {
        $counter = fn () => DB::table('invoice_number_counters')->where('kind', 'receipt')->where('year', 2026);
        DB::table('invoice_number_counters')->insert(['kind' => 'receipt', 'year' => 2026]);

        schemaAccepts(fn () => $counter()->update(['last_no' => DB::raw('last_no + 1')]));
        schemaAccepts(fn () => $counter()->update(['last_no' => 2]));
        schemaRefuses(fn () => $counter()->update(['last_no' => 4]), 'may only move from 2 to 3, not to 4');
        schemaRefuses(fn () => $counter()->update(['last_no' => 1]), 'may only move from 2 to 3, not to 1');
        schemaRefuses(fn () => $counter()->update(['year' => 2027]), 'the series never changes');
        schemaRefuses(fn () => $counter()->delete(), 'never removed');
        schemaRefuses(fn () => DB::statement('TRUNCATE invoice_number_counters'), 'never removed');
        schemaRefuses(fn () => DB::table('invoice_number_counters')->insert(['kind' => 'receipt', 'year' => 2026]), 'invoice_number_counters_pkey');
        schemaRefuses(fn () => DB::table('invoice_number_counters')->insert(['kind' => 'bill', 'year' => 2026]), 'invoice_number_counters_kind_check');
        schemaRefuses(fn () => DB::table('invoice_number_counters')->insert(['kind' => 'invoice', 'year' => 1999]), 'invoice_number_counters_year_check');
        schemaRefuses(fn () => DB::table('invoice_number_counters')->insert(['kind' => 'invoice', 'year' => 2026, 'last_no' => -1]), 'invoice_number_counters_last_no_check');
        expect($counter()->value('last_no'))->toBe(2);
    });
});

describe('withdrawal_requests', function (): void {
    it('refuses values outside the rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => WithdrawalRequest::factory()->create($values), $constraint);
    })->with([
        'zero amount' => [['amount_taka' => 0], 'withdrawal_requests_amount_taka_check'],
        'available below the minimum' => [['available_at_request_taka' => 900, 'amount_taka' => 500], 'withdrawal_requests_balance_check'],
        'amount over available' => [['amount_taka' => 5001], 'withdrawal_requests_balance_check'],
        'negative available' => [['available_at_request_taka' => -1, 'minimum_taka_snapshot' => -1], 'withdrawal_requests_available_at_request_taka_check'],
        'negative minimum' => [['minimum_taka_snapshot' => -1], 'withdrawal_requests_minimum_taka_snapshot_check'],
        'status' => [['status' => 'open'], 'withdrawal_requests_status_check'],
        'approved without the decision (R2)' => [['status' => 'approved'], 'withdrawal_requests_decision_check'],
        'paid without the decision (R2)' => [['status' => 'paid'], 'withdrawal_requests_decision_check'],
        'rejected without a reason' => [['status' => 'rejected'], 'withdrawal_requests_rejected_check'],
    ]);

    it('refuses an approval without its entry, and in_payout without its item', function (): void {
        schemaRefuses(fn () => WithdrawalRequest::factory()->approved()->create(['approval_entry_id' => null]), 'withdrawal_requests_decision_check');
        schemaRefuses(fn () => WithdrawalRequest::factory()->approved()->create(['decided_by' => null]), 'withdrawal_requests_decision_check');
        schemaRefuses(fn () => WithdrawalRequest::factory()->approved()->create(['status' => 'in_payout']), 'withdrawal_requests_payout_item_check');
    });

    it('keeps one open request per doctor', function (string $openStatus): void {
        $doctorId = match ($openStatus) {
            'requested' => WithdrawalRequest::factory()->create()->doctor_id,
            'approved' => WithdrawalRequest::factory()->approved()->create()->doctor_id,
            'in_payout' => PayoutItem::factory()->create()->doctor_id,
        };

        schemaRefuses(fn () => WithdrawalRequest::factory()->create(['doctor_id' => $doctorId]), 'withdrawal_requests_one_open_unique');
    })->with(['requested', 'approved', 'in_payout']);

    it('frees the doctor for a new request once the old one is closed', function (): void {
        $old = WithdrawalRequest::factory()->create();
        $old->update(['status' => 'rejected', 'decided_at' => CarbonImmutable::now(), 'reject_reason' => 'bank details changed']);

        schemaAccepts(fn () => WithdrawalRequest::factory()->create(['doctor_id' => $old->doctor_id]));
    });

    it('allows only the request status moves', function (): void {
        $request = WithdrawalRequest::factory()->create();
        $rejected = WithdrawalRequest::factory()->create();
        $rejected->update(['status' => 'rejected', 'decided_at' => CarbonImmutable::now(), 'reject_reason' => 'not enough']);
        $cancelled = WithdrawalRequest::factory()->create(['status' => 'cancelled']);

        schemaRefuses(fn () => $request->refresh()->update(['status' => 'in_payout']), 'may not move from requested to in_payout');
        schemaRefuses(fn () => $rejected->refresh()->update(['status' => 'requested']), 'may not move from rejected to requested');
        schemaRefuses(fn () => $cancelled->refresh()->update(['status' => 'requested']), 'may not move from cancelled to requested');
        schemaAccepts(fn () => $request->refresh()->update(['status' => 'cancelled']));
    });

    it('freezes doctor, amount and approval entry once the request left requested', function (): void {
        $request = WithdrawalRequest::factory()->approved()->create();

        schemaRefuses(fn () => $request->refresh()->update(['amount_taka' => 2000]), 'doctor and amounts are frozen');
        schemaRefuses(fn () => $request->refresh()->update(['available_at_request_taka' => 9000]), 'doctor and amounts are frozen');
        schemaRefuses(fn () => $request->refresh()->update(['approval_entry_id' => PatientDueFactory::sampleEntryId(EntryKind::PayoutApproved)]), 'approval entry never changes');
    });

    it('keeps one request per approval entry (R5)', function (): void {
        $request = WithdrawalRequest::factory()->approved()->create();

        schemaRefuses(fn () => WithdrawalRequest::factory()->approved()->create(['approval_entry_id' => $request->approval_entry_id]), 'withdrawal_requests_approval_entry_id_unique');
    });
});

describe('payout runs and items (plan decision 4, R2)', function (): void {
    it('refuses run values outside the rules', function (array $values, string $constraint): void {
        $creator = User::factory()->create();

        schemaRefuses(fn () => PayoutRun::factory()->create(['created_by' => $creator->id, ...$values]), $constraint);
    })->with([
        'approved without an approver (R2)' => [['status' => 'approved'], 'payout_runs_approved_check'],
        'paid without an approver (R2)' => [['status' => 'paid', 'paid_at' => '2026-12-02 10:00:00+00'], 'payout_runs_approved_check'],
        'negative total' => [['total_taka' => -1], 'payout_runs_total_taka_check'],
    ]);

    it('needs two people and a paid time on a run', function (): void {
        $run = PayoutRun::factory()->create();

        schemaRefuses(fn () => PayoutRun::factory()->create(['status' => 'open', 'approved_by' => User::factory()]), 'payout_runs_status_check');

        schemaRefuses(fn () => $run->refresh()->update(['status' => 'approved', 'approved_by' => $run->created_by]), 'payout_runs_two_people_check');
        schemaRefuses(fn () => $run->refresh()->update(['status' => 'approved']), 'payout_runs_approved_check');
        $run->update(['status' => 'approved', 'approved_by' => User::factory()->create()->id]);
        schemaRefuses(fn () => $run->refresh()->update(['status' => 'paid']), 'payout_runs_paid_at_check');
        schemaAccepts(fn () => $run->refresh()->update(['status' => 'paid', 'paid_at' => CarbonImmutable::now()]));
    });

    it('refuses an item for a request that is not approved', function (string $status): void {
        $request = WithdrawalRequest::factory()->create();
        if ($status !== 'requested') {
            $request->update(['status' => $status, 'decided_at' => CarbonImmutable::now(), 'reject_reason' => 'not this time']);
        }

        schemaRefuses(fn () => PayoutItem::factory()->create(['withdrawal_request_id' => $request->id]), "is {$status}, only an approved request can be paid out");
    })->with(['requested', 'rejected', 'cancelled']);

    it('refuses an item whose amount or doctor differs from its request (composite FK)', function (): void {
        $request = WithdrawalRequest::factory()->approved()->create();

        schemaRefuses(fn () => PayoutItem::factory()->create(['withdrawal_request_id' => $request->id, 'amount_taka' => 2999]), 'payout_items_request_foreign');
        schemaRefuses(fn () => PayoutItem::factory()->create(['withdrawal_request_id' => $request->id, 'doctor_id' => Doctor::factory()->create()->id]), 'payout_items_request_foreign');
        schemaAccepts(fn () => PayoutItem::factory()->create(['withdrawal_request_id' => $request->id]));
    });

    it('refuses a second item for one request, and two items of one doctor in one run', function (): void {
        $item = PayoutItem::factory()->create();

        // The request is in_payout now, so the item trigger refuses before the UNIQUE.
        schemaRefuses(fn () => PayoutItem::factory()->create(['withdrawal_request_id' => $item->withdrawal_request_id]), 'only an approved request');

        // The bank refused the first transfer: the request fails, the doctor asks again, finance adds it to the same run.
        $item->update(paymentsItemEnds('failed'));
        WithdrawalRequest::query()->whereKey($item->withdrawal_request_id)->update(['status' => 'failed']);
        $again = WithdrawalRequest::factory()->approved()->create(['doctor_id' => $item->doctor_id]);

        schemaRefuses(fn () => PayoutItem::factory()->create(['payout_run_id' => $item->payout_run_id, 'withdrawal_request_id' => $again->id]), 'payout_items_run_doctor_unique');
        schemaAccepts(fn () => PayoutItem::factory()->create(['withdrawal_request_id' => $again->id]));
    });

    it('creates items only pending and only in a draft run, and removes them only from a draft run', function (): void {
        $approvedRun = paymentsApprovedRun();
        $item = PayoutItem::factory()->create();

        schemaRefuses(fn () => PayoutItem::factory()->create(['status' => 'paid']), 'a payout item is created pending, not paid');
        schemaRefuses(fn () => PayoutItem::factory()->create(['payout_run_id' => $approvedRun->id]), 'items are added only to a draft run');
        PayoutRun::query()->whereKey($item->payout_run_id)->update(['status' => 'approved', 'approved_by' => User::factory()->create()->id]);
        schemaRefuses(fn () => PayoutItem::query()->whereKey($item->id)->delete(), 'items are removed only from a draft run');
    });

    it('pays an item only once its run is approved', function (): void {
        $item = PayoutItem::factory()->create();

        schemaRefuses(fn () => $item->refresh()->update(['status' => 'paid']), 'cannot be paid while its run');
        PayoutRun::query()->whereKey($item->payout_run_id)->update(['status' => 'approved', 'approved_by' => User::factory()->create()->id]);
        schemaAccepts(fn () => $item->refresh()->update(paymentsItemEnds('paid')));
        schemaRefuses(fn () => $item->refresh()->update(['status' => 'failed']), 'may not move from paid to failed');
    });

    it('never changes an item run, request, doctor or amount', function (): void {
        $item = PayoutItem::factory()->create();

        schemaRefuses(fn () => $item->refresh()->update(['payout_run_id' => PayoutRun::factory()->create()->id]), 'never change');
        schemaRefuses(fn () => $item->refresh()->update(['amount_taka' => 1]), 'never change');
    });

    it('checks the run total against its items at commit', function (): void {
        $item = PayoutItem::factory()->create();
        $run = PayoutRun::query()->findOrFail($item->payout_run_id);

        paymentsRefusesAtCommit(fn () => $run->refresh()->update(['total_taka' => 3001]), 'total is 3001 taka but its items sum to 3000 taka');
        paymentsRefusesAtCommit(fn () => PayoutRun::factory()->create(['total_taka' => 100]), 'total is 100 taka but its items sum to 0 taka');
        paymentsRefusesAtCommit(function () use ($item): void {
            WithdrawalRequest::query()->whereKey($item->withdrawal_request_id)->update(['status' => 'approved', 'payout_item_id' => null]);
            $item->delete();
        }, 'total is 3000 taka but its items sum to 0 taka');
    });

    it('accepts a run whose total is the sum of its items', function (): void {
        $run = PayoutRun::factory()->create();
        PayoutItem::factory()->count(2)->create(['payout_run_id' => $run->id]);

        paymentsAcceptsAtCommit(fn () => $run->refresh()->update(['status' => 'approved', 'approved_by' => User::factory()->create()->id]));
        expect($run->fresh()?->total_taka)->toBe(6000);
    });

    it('freezes an approved batch: total, schedule, maker and approver', function (): void {
        $run = paymentsApprovedRun();

        schemaRefuses(fn () => $run->refresh()->update(['total_taka' => 5]), 'the approved batch is frozen');
        schemaRefuses(fn () => $run->refresh()->update(['scheduled_for' => '2026-12-31']), 'the approved batch is frozen');
        schemaRefuses(fn () => $run->refresh()->update(['approved_by' => User::factory()->create()->id]), 'maker and approver never change');
        schemaRefuses(fn () => $run->refresh()->update(['created_by' => User::factory()->create()->id]), 'maker and approver never change');
    });

    it('allows only the run status moves, never cancelling paid money or paying pending items', function (): void {
        $item = PayoutItem::factory()->create();
        $run = PayoutRun::query()->findOrFail($item->payout_run_id);

        schemaRefuses(fn () => $run->refresh()->update(['status' => 'paid', 'paid_at' => CarbonImmutable::now()]), 'may not move from draft to paid');
        $run->update(['status' => 'approved', 'approved_by' => User::factory()->create()->id]);
        schemaRefuses(fn () => $run->refresh()->update(['status' => 'draft']), 'may not move from approved to draft');
        schemaRefuses(fn () => $run->refresh()->update(['status' => 'paid', 'paid_at' => CarbonImmutable::now()]), 'still has pending items');
        $item->update(paymentsItemEnds('paid'));
        schemaRefuses(fn () => $run->refresh()->update(['status' => 'cancelled']), 'has paid items and cannot be cancelled');
        schemaAccepts(fn () => $run->refresh()->update(['status' => 'paid', 'paid_at' => CarbonImmutable::now()]));
        schemaRefuses(fn () => $run->refresh()->update(['status' => 'cancelled']), 'may not move from paid to cancelled');
    });

    it('refuses rejecting or cancelling a request while its item is pending or paid (R2)', function (string $requestStatus): void {
        $item = PayoutItem::factory()->create();
        $request = WithdrawalRequest::query()->findOrFail($item->withdrawal_request_id);
        if ($requestStatus === 'approved') {
            // Even when the request was moved back to approved, the pending item still holds it.
            $request->update(['status' => 'approved']);
        }

        schemaRefuses(fn () => $request->refresh()->update(['status' => 'rejected', 'reject_reason' => 'bank details changed']), 'pending or paid payout item');
        schemaRefuses(fn () => $request->refresh()->update(['status' => 'cancelled']), 'pending or paid payout item');
    })->with(['in_payout', 'approved']);

    it('lets a request close once its item failed, and pays it only when its item is paid', function (): void {
        $item = PayoutItem::factory()->create();
        $request = WithdrawalRequest::query()->findOrFail($item->withdrawal_request_id);
        PayoutRun::query()->whereKey($item->payout_run_id)->update(['status' => 'approved', 'approved_by' => User::factory()->create()->id]);

        schemaRefuses(fn () => $request->refresh()->update(['status' => 'paid']), 'only when its payout item is paid (it is pending)');
        $item->update(paymentsItemEnds('paid'));
        schemaAccepts(fn () => $request->refresh()->update(['status' => 'paid']));

        $failedItem = PayoutItem::factory()->create();
        $failedRequest = WithdrawalRequest::query()->findOrFail($failedItem->withdrawal_request_id);
        $failedItem->update(paymentsItemEnds('failed'));
        schemaAccepts(fn () => $failedRequest->refresh()->update(['status' => 'failed']));
    });

    it('lets a request name only the item that pays it (back pointer composite FK)', function (): void {
        $item = PayoutItem::factory()->create();
        $other = WithdrawalRequest::factory()->approved()->create();

        schemaRefuses(fn () => $other->refresh()->update(['status' => 'in_payout', 'payout_item_id' => $item->id]), 'withdrawal_requests_payout_item_foreign');
        schemaRefuses(fn () => $other->refresh()->update(['payout_item_id' => paymentsMissingId()]), 'withdrawal_requests_payout_item_foreign');
    });

    it('keeps one item per journal entry (R5) and the run while items point at it', function (): void {
        $item = PayoutItem::factory()->create(['journal_entry_id' => PatientDueFactory::sampleEntryId(EntryKind::PayoutPaid)]);

        schemaRefuses(fn () => PayoutItem::factory()->create(['journal_entry_id' => $item->journal_entry_id]), 'payout_items_journal_entry_id_unique');
        schemaRefuses(fn () => DB::table('payout_runs')->where('id', $item->payout_run_id)->delete(), 'payout_items_payout_run_id_foreign');
    });
});

describe('settlement imports and rows', function (): void {
    it('refuses import values outside the rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => SettlementImport::factory()->create($values), $constraint);
    })->with([
        'gateway' => [['gateway' => 'bkash'], 'settlement_imports_gateway_check'],
        'period backwards' => [['period_end' => '2026-11-30'], 'settlement_imports_period_check'],
        'negative count' => [['row_count' => -1], 'settlement_imports_counts_check'],
        'more matched than rows' => [['row_count' => 1, 'matched_count' => 1, 'mismatch_count' => 1], 'settlement_imports_counts_check'],
    ]);

    it('refuses row values outside the rules and accepts a negative amount (refund or chargeback)', function (): void {
        schemaRefuses(fn () => SettlementRow::factory()->create(['match_status' => 'ok']), 'settlement_rows_match_status_check');
        schemaRefuses(fn () => SettlementRow::factory()->create(['fee_taka' => -1]), 'settlement_rows_fee_taka_check');
        schemaRefuses(fn () => SettlementRow::factory()->create(['match_status' => 'matched']), 'settlement_rows_matched_payment_check');
        schemaAccepts(fn () => SettlementRow::factory()->create(['amount_taka' => -500, 'match_status' => 'missing_in_gateway']));
    });

    it('matches a payment at most once, and posts each row once (R5)', function (): void {
        $payment = Payment::factory()->paid()->create();
        $row = SettlementRow::factory()->create(['payment_id' => $payment->id, 'match_status' => 'matched',
            'journal_entry_id' => PatientDueFactory::sampleEntryId(EntryKind::GatewaySettlement)]);

        schemaRefuses(fn () => SettlementRow::factory()->create(['payment_id' => $payment->id, 'match_status' => 'matched']), 'settlement_rows_matched_payment_unique');
        schemaAccepts(fn () => SettlementRow::factory()->create(['payment_id' => $payment->id, 'match_status' => 'duplicate']));
        schemaRefuses(fn () => SettlementRow::factory()->create(['journal_entry_id' => $row->journal_entry_id]), 'settlement_rows_journal_entry_id_unique');
        // A paid payment is never deleted (round 1); that guard fires before the settlement row FK.
        schemaRefuses(fn () => Payment::query()->whereKey($payment->id)->delete(), 'received money and is never deleted');
    });

    it('takes its rows with it (CASCADE) and keeps its file and importer', function (): void {
        $row = SettlementRow::factory()->create();
        $import = SettlementImport::query()->findOrFail($row->import_id);

        schemaRefuses(fn () => DB::table('files')->where('id', $import->file_id)->delete(), 'settlement_imports_file_id_foreign');
        schemaRefuses(fn () => User::query()->whereKey($import->imported_by)->delete(), 'settlement_imports_imported_by_foreign');
        $import->delete();
        expect(SettlementRow::query()->whereKey($row->id)->exists())->toBeFalse();
    });
});

describe('verifier round 1 (WP-04): settled money stays settled', function (): void {
    it('enters the settled family only through paid or free, so the settle check always runs (HIGH 1)', function (string $status): void {
        $checkout = Checkout::factory()->create();

        schemaRefuses(fn () => $checkout->refresh()->update(['status' => $status, 'money_paid_taka' => 500]), "may not move to {$status}");
        schemaRefuses(fn () => Checkout::factory()->create(['status' => $status, 'money_paid_taka' => 500]), "is created {$status}");
    })->with(['partially_refunded', 'refunded']);

    it('refuses a second plain paid payment on a settled checkout; a late one is allowed (MEDIUM 1)', function (): void {
        $checkout = paymentsPaidCheckout();

        schemaRefuses(fn () => Payment::factory()->paid()->create(['checkout_id' => $checkout->id, 'amount_taka' => 500]), 'must be marked late_after_hold');
        schemaAccepts(fn () => Payment::factory()->paid()->create(['checkout_id' => $checkout->id, 'amount_taka' => 500, 'late_after_hold' => true]));
    });

    it('refuses an unpaid payment turning plain paid on a settled checkout (MEDIUM 1)', function (): void {
        $checkout = paymentsPaidCheckout();
        $late = Payment::factory()->create(['checkout_id' => $checkout->id, 'amount_taka' => 500]);

        schemaRefuses(fn () => $late->refresh()->update(['status' => 'paid', 'paid_at' => now()]), 'must be marked late_after_hold');
    });

    it('never deletes a payment that received money (MEDIUM 1)', function (): void {
        $checkout = paymentsPaidCheckout();

        schemaRefuses(fn () => Payment::query()->where('checkout_id', $checkout->id)->delete(), 'received money and is never deleted');
        schemaRefuses(fn () => DB::statement('TRUNCATE payments CASCADE'), 'TRUNCATE');
    });

    it('never deletes a due: an open due is waived, a paid one is history (MEDIUM 1)', function (): void {
        $due = PatientDue::factory()->create();

        schemaRefuses(fn () => $due->delete(), 'is never deleted');
        schemaRefuses(fn () => DB::statement('TRUNCATE patient_dues CASCADE'), 'TRUNCATE');
    });

    it('pays a payout item only while its request is in payout (HIGH 2)', function (): void {
        $item = PayoutItem::factory()->create();
        PayoutRun::query()->whereKey($item->payout_run_id)->update(['status' => 'approved', 'approved_by' => User::factory()->create()->id]);

        schemaRefuses(fn () => WithdrawalRequest::query()->whereKey($item->withdrawal_request_id)->update(['status' => 'failed']), 'cannot be failed');
        schemaRefuses(fn () => WithdrawalRequest::query()->whereKey($item->withdrawal_request_id)->update(['status' => 'approved']), 'cannot be approved');
    });

    it('creates a refund only as requested (LOW)', function (string $status): void {
        schemaRefuses(fn () => paymentsCashRefund(paymentsPaidCheckout(), 100, ['status' => $status]), 'a refund is created requested');
    })->with(['approved', 'initiated', 'succeeded']);

    it('posts one ledger entry per source, except corrections (R5 journal_entries_one_per_source)', function (): void {
        $source = paymentsMissingId();
        $insert = fn () => DB::statement("INSERT INTO journal_entries (book, kind, source_type, source_id, occurred_at) VALUES ('money_bdt', 'refund', 'refund', ?, now())", [$source]);
        $insert();

        schemaRefuses($insert, 'journal_entries_one_per_source');
        schemaAccepts(fn () => DB::statement("INSERT INTO journal_entries (book, kind, source_type, source_id, occurred_at) VALUES ('reward_tokens', 'refund', 'refund', ?, now())", [$source]));
    });

    it("ties a due to its own booking's patient (R9 patient_dues_booking_person_foreign)", function (): void {
        schemaRefuses(fn () => PatientDue::factory()->create(['booking_id' => Booking::factory()->create()->id]), 'patient_dues_booking_person_foreign');
    });
});

describe('round 1 follow-up (security review): a free checkout is final', function (): void {
    it('never turns a free checkout into a paid one with a new total, skipping the settle check', function (): void {
        $checkout = Checkout::factory()->create(['subtotal_taka' => 0, 'total_taka' => 0]);
        paymentsAcceptsAtCommit(fn () => $checkout->refresh()->update(['status' => 'free']));

        schemaRefuses(fn () => $checkout->refresh()->update(['status' => 'paid', 'subtotal_taka' => 500, 'total_taka' => 500, 'money_paid_taka' => 500]), 'is free');
        schemaRefuses(fn () => $checkout->refresh()->update(['subtotal_taka' => 500, 'total_taka' => 500]), 'is free');
    });
});

describe('verifier round 2 (WP-04)', function (): void {
    it('refunds a duplicate late payment AND the patient\'s own refund: the late refund draws on its own payment (HIGH 1)', function (): void {
        $checkout = paymentsPaidCheckout();
        $original = Payment::query()->where('checkout_id', $checkout->id)->value('id');
        $late = Payment::factory()->paid()->create(['checkout_id' => $checkout->id, 'amount_taka' => 500, 'late_after_hold' => true]);
        Refund::factory()->walkedTo('succeeded')->create(['checkout_id' => $checkout->id, 'payment_id' => $late->id,
            'amount_taka' => 500, 'cash_taka' => 500, 'completed_at' => now()]);

        schemaAccepts(fn () => Refund::factory()->create(['checkout_id' => $checkout->id, 'payment_id' => $original, 'amount_taka' => 500, 'cash_taka' => 500]));
        schemaRefuses(fn () => Refund::factory()->create(['checkout_id' => $checkout->id, 'payment_id' => $original, 'amount_taka' => 1, 'cash_taka' => 1]), 'more than the 500 taka paid');
    });

    it('refuses a refund on a late payment that is not all cash back to it (no side door around both caps)', function (): void {
        $checkout = paymentsPaidCheckout(['wallet_used_taka' => 100, 'total_taka' => 400, 'subtotal_taka' => 500]);
        $late = Payment::factory()->paid()->create(['checkout_id' => $checkout->id, 'amount_taka' => 400, 'late_after_hold' => true]);

        schemaRefuses(fn () => Refund::factory()->create(['checkout_id' => $checkout->id, 'payment_id' => $late->id,
            'amount_taka' => 100, 'cash_taka' => 0, 'wallet_taka' => 100, 'destination' => 'wallet']), 'all cash back to that payment');
    });

    it('freezes every column of a free checkout (LOW 1)', function (): void {
        $checkout = Checkout::factory()->create(['subtotal_taka' => 0, 'total_taka' => 0]);
        paymentsAcceptsAtCommit(fn () => $checkout->refresh()->update(['status' => 'free']));

        schemaRefuses(fn () => $checkout->refresh()->update(['money_model' => 'pass_through']), 'is free');
        schemaRefuses(fn () => $checkout->refresh()->update(['payer_user_id' => User::factory()->create()->id]), 'is free');
    });

    it('never creates a payment already refunded (LOW 2)', function (string $status): void {
        schemaRefuses(fn () => Payment::factory()->create(['status' => $status, 'paid_at' => now()]), "a payment is created {$status}");
    })->with(['partially_refunded', 'refunded']);

    it('refuses TRUNCATE of the payout tables (LOW 4)', function (string $table): void {
        schemaRefuses(fn () => DB::statement("TRUNCATE {$table} CASCADE"), 'TRUNCATE refused');
    })->with(['withdrawal_requests', 'payout_runs', 'payout_items', 'settlement_rows', 'settlement_imports']);

    it('keeps a payment while a settlement row points at it (RESTRICT, LOW 5)', function (): void {
        $pending = Payment::factory()->create(['status' => 'pending']);
        SettlementRow::factory()->create(['payment_id' => $pending->id, 'match_status' => 'duplicate']);

        schemaRefuses(fn () => Payment::query()->whereKey($pending->id)->delete(), 'settlement_rows_payment_id_foreign');
    });
});

describe('verifier round 3 (WP-04)', function (): void {
    it('freezes late_after_hold while a live refund names the payment, so refunds cannot slip out of the checkout cap (LOW 1)', function (): void {
        $checkout = Checkout::factory()->create(['subtotal_taka' => 100, 'total_taka' => 50, 'wallet_used_taka' => 50, 'money_paid_taka' => 50]);
        Payment::factory()->paid()->create(['checkout_id' => $checkout->id, 'amount_taka' => 50]);
        $pending = Payment::factory()->create(['checkout_id' => $checkout->id, 'amount_taka' => 10, 'status' => 'pending']);
        Refund::factory()->create(['checkout_id' => $checkout->id, 'payment_id' => $pending->id,
            'amount_taka' => 50, 'cash_taka' => 0, 'wallet_taka' => 50, 'from_payment_taka' => 0, 'destination' => 'wallet']);

        schemaRefuses(fn () => $pending->refresh()->update(['late_after_hold' => true]), 'late_after_hold is frozen while a refund names it');
    });

    it('still lets a pending payment be marked late when no refund names it', function (): void {
        $checkout = Checkout::factory()->create(['subtotal_taka' => 100, 'total_taka' => 100]);
        $pending = Payment::factory()->create(['checkout_id' => $checkout->id, 'amount_taka' => 100, 'status' => 'pending']);

        schemaAccepts(fn () => $pending->refresh()->update(['late_after_hold' => true]));
    });
});
