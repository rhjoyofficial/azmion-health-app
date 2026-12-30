<?php

declare(strict_types=1);

use App\Core\Ledger\EntryKind;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PayoutItem;
use App\Modules\Payments\Models\PayoutRun;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Models\WithdrawalRequest;
use Database\Factories\Payments\PatientDueFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * Migration 2026_12_24_013020 (plan-WP-13, 13b): money out of a wallet, corrections of a wallet by hand, holds on the money of a doctor,
 * and the account a doctor is paid to. The rules that the database itself keeps, and the way back.
 */

const WP13B_MIGRATION = '2026_12_24_013020_create_wallet_payouts_and_holds';

/** 13c stands on top: a row of the bank's file may be about a wallet payout. */
const WP13B_ON_TOP = '2026_12_24_013025_guard_payouts_and_extend_bank_files';

/** A payment by card of 500 taka, of which $given were given back into the wallet of its payer. */
function wp13b_card(int $given = 200, array $user = [], string $gateway = 'sslcommerz'): Payment
{
    $login = User::factory()->create($user);
    $person = Person::factory()->create(['user_id' => $login->id, 'is_sample' => $user['is_sample'] ?? false]);
    $basket = Checkout::factory()->paid()->create(['person_id' => $person->id, 'payer_user_id' => $login->id]);
    $payment = Payment::factory()->paid()->create(['checkout_id' => $basket->id, 'amount_taka' => $basket->total_taka, 'gateway' => $gateway]);
    if ($given > 0) {
        Refund::factory()->walkedTo('succeeded')->create(['checkout_id' => $basket->id, 'payment_id' => $payment->id, 'amount_taka' => $given, 'cash_taka' => 0,
            'wallet_taka' => $given, 'destination' => 'wallet', 'completed_at' => now()]);
    }

    return $payment;
}

function wp13b_row(string $table, array $values): string
{
    return (string) DB::table($table)->insertGetId($values);
}

function wp13b_entry(string $kind = 'wallet_payout'): string
{
    return PatientDueFactory::sampleEntryId(EntryKind::from($kind));
}

/** Back to the card of this payment. */
function wp13b_to_card(Payment $payment, int $taka = 200, array $more = []): string
{
    return wp13b_row('wallet_payouts', ['user_id' => $payment->checkout->payer_user_id, 'amount_taka' => $taka, 'payment_id' => $payment->id, 'status' => 'approved',
        'agreed_entry_id' => wp13b_entry(), ...$more]);
}

/** To an account, asked for by the patient. */
function wp13b_to_account(array $more = []): string
{
    return wp13b_row('wallet_payouts', ['user_id' => $more['user_id'] ?? User::factory()->create()->id, 'amount_taka' => 300, 'status' => 'requested',
        'account_name' => 'Rahima Begum', 'account_enc' => 'locked', 'account_last4' => '4321', 'pay_after' => '2027-01-17 06:00+00', ...$more]);
}

/** @param array<string, mixed> $values */
function wp13b_write(string $id, array $values, string $table = 'wallet_payouts'): Closure
{
    return fn (): int => DB::table($table)->where('id', $id)->update($values);
}

/** Two people of the office say yes to this. */
function wp13b_agreed(string $payoutId, int $taka = 300, string $what = 'pay', string $end = 'approved'): void
{
    [$ann, $ben] = User::factory()->kind('staff')->count(2)->create()->all();
    $id = wp13b_row('money_approvals', ['kind' => 'wallet_payout', 'subject_id' => $payoutId, 'amount_taka' => $taka, 'reason' => 'The name is that of the payer',
        'payload' => json_encode(['what' => $what]), 'payload_hash' => DB::raw("decode(repeat('ab', 32), 'hex')"), 'requested_by' => $ann->id, 'expires_at' => now()->addDays(7),
        'beneficiary_user_id' => DB::table('wallet_payouts')->where('id', $payoutId)->value('user_id')]);
    DB::table('money_approvals')->where('id', $id)->update(['status' => $end, 'decided_by' => $ben->id]);
}

/** To an account, and two people have agreed. */
function wp13b_agreed_payout(): string
{
    $id = wp13b_to_account();
    wp13b_agreed($id);
    wp13b_write($id, ['status' => 'approved', 'agreed_entry_id' => wp13b_entry()])();

    return $id;
}

describe('wallet money back to a card', function (): void {
    it('is born agreed, gets a number before it leaves, and ends once', function (): void {
        $id = wp13b_to_card(wp13b_card());

        schemaRefuses(wp13b_write($id, ['status' => 'paid', 'end_entry_id' => wp13b_entry('wallet_payout_sent'), 'ended_at' => now()]), 'may not move from approved to paid');
        schemaRefuses(wp13b_write($id, ['status' => 'initiated', 'sent_at' => now()]), 'wallet_payouts_sent_check');
        schemaAccepts(wp13b_write($id, ['status' => 'initiated', 'sent_at' => now(), 'gateway_refund_no' => 'R1', 'next_check_at' => now()]));
        schemaRefuses(wp13b_write($id, ['gateway_refund_no' => 'R2']), 'never change');
        schemaRefuses(wp13b_write($id, ['status' => 'approved']), 'may not move from initiated to approved');
        schemaRefuses(wp13b_write($id, ['status' => 'paid', 'ended_at' => now(), 'next_check_at' => null]), 'wallet_payouts_end_check');
        schemaRefuses(wp13b_write($id, ['status' => 'paid', 'ended_at' => now(), 'end_entry_id' => wp13b_entry('wallet_payout_sent')]), 'wallet_payouts_sent_check');
        schemaAccepts(wp13b_write($id, ['status' => 'paid', 'ended_at' => now(), 'end_entry_id' => wp13b_entry('wallet_payout_sent'), 'next_check_at' => null]));
        schemaRefuses(wp13b_write($id, ['status' => 'failed']), 'may not move from paid to failed');
        schemaRefuses(wp13b_write($id, ['returned_at' => now(), 'return_entry_id' => wp13b_entry('wallet_payout_failed')]), 'wallet_payouts_returned_check');
    });

    it('is never more than this payment has given to the wallet and not got back', function (): void {
        $payment = wp13b_card(200);

        schemaRefuses(fn () => wp13b_to_card($payment, 201), 'more than the 200 taka it gave to the wallet');
        $first = wp13b_to_card($payment, 150);
        schemaRefuses(fn () => wp13b_to_card($payment, 51), 'more than the 200 taka');
        schemaAccepts(fn () => wp13b_to_card($payment, 50));
        // What did not arrive counts no more. The bank may still be asked about it for some days.
        wp13b_write($first, ['status' => 'initiated', 'sent_at' => now(), 'gateway_refund_no' => 'R1'])();
        wp13b_write($first, ['status' => 'failed', 'ended_at' => now(), 'end_entry_id' => wp13b_entry('wallet_payout_failed'), 'next_check_at' => now()->addDay()])();
        schemaAccepts(fn () => wp13b_to_card($payment, 150));
        schemaRefuses(fn () => wp13b_to_card(wp13b_card(0), 1), 'more than the 0 taka');
    });

    it('goes to the card of the same login only', function (): void {
        $payment = wp13b_card();

        schemaRefuses(fn () => wp13b_to_card($payment, 100, ['user_id' => User::factory()->create()->id]), 'another login');
    });

    it('names no account and waits for nobody', function (array $more, string $words): void {
        schemaRefuses(fn () => wp13b_to_card(wp13b_card(), 100, $more), $words);
    })->with([
        'asked for' => [['status' => 'requested', 'agreed_entry_id' => null], 'is created approved'],
        'sent at once' => [['status' => 'initiated', 'gateway_refund_no' => 'R1', 'sent_at' => '2027-01-15 06:00+00'], 'is created approved'],
        'without its entry' => [['agreed_entry_id' => null], 'wallet_payouts_agreed_check'],
        'an account' => [['account_last4' => '4321'], 'wallet_payouts_way_check'],
        'a waiting time' => [['pay_after' => '2027-01-17 06:00+00'], 'wallet_payouts_way_check'],
        'nothing' => [['amount_taka' => 0], 'wallet_payouts_amount_taka_check'],
    ]);

    it('has one number of its own', function (): void {
        $send = fn (string $id): Closure => wp13b_write($id, ['status' => 'initiated', 'sent_at' => now(), 'gateway_refund_no' => 'R1']);

        schemaAccepts($send(wp13b_to_card(wp13b_card())));
        schemaRefuses($send(wp13b_to_card(wp13b_card())), 'wallet_payouts_gateway_refund_no_unique');
    });
});

describe('wallet money to an account', function (): void {
    it('needs a yes of two people about this very sum', function (): void {
        $agree = fn (string $id): Closure => wp13b_write($id, ['status' => 'approved', 'agreed_entry_id' => wp13b_entry()]);
        $id = wp13b_to_account();

        schemaRefuses($agree($id), 'needs two people');
        wp13b_agreed($id, 299);
        schemaRefuses($agree($id), 'needs two people');
        wp13b_agreed($id, 300, 'failed');
        schemaRefuses($agree($id), 'needs two people');
        wp13b_agreed($id, 300, 'pay', 'refused');
        schemaRefuses($agree($id), 'needs two people');
        wp13b_agreed($id);
        schemaAccepts($agree($id));
    });

    it('is paid with a reference and not before its time', function (): void {
        $id = wp13b_agreed_payout();
        $pay = fn (array $more): Closure => wp13b_write($id, ['status' => 'paid', 'end_entry_id' => wp13b_entry('wallet_payout_sent'), 'reference' => 'BEFTN 77', 'ended_at' => '2027-01-17 06:00+00', ...$more]);

        schemaRefuses($pay(['reference' => null]), 'wallet_payouts_paid_check');
        schemaRefuses($pay(['reference' => ' ']), 'wallet_payouts_paid_check');
        schemaRefuses($pay(['ended_at' => '2027-01-17 05:59+00']), 'wallet_payouts_paid_check');
        schemaRefuses(wp13b_write($id, ['status' => 'initiated', 'sent_at' => now(), 'gateway_refund_no' => 'R1']), 'may not move from approved to initiated');
        schemaAccepts($pay([]));
        schemaRefuses(wp13b_write($id, ['reference' => 'BEFTN 78']), 'never change');
    });

    it('may be refused before the yes, or fail after it', function (): void {
        $asked = wp13b_to_account();
        schemaRefuses(wp13b_write($asked, ['status' => 'failed', 'ended_at' => now()]), 'may not move from requested to failed');
        schemaRefuses(wp13b_write($asked, ['status' => 'refused']), 'wallet_payouts_end_check');
        schemaAccepts(wp13b_write($asked, ['status' => 'refused', 'ended_at' => now()]));
        schemaRefuses(wp13b_write($asked, ['status' => 'approved']), 'may not move from refused to approved');

        $agreed = wp13b_agreed_payout();
        schemaRefuses(wp13b_write($agreed, ['status' => 'refused', 'ended_at' => now()]), 'may not move from approved to refused');
        schemaAccepts(wp13b_write($agreed, ['status' => 'failed', 'ended_at' => now(), 'end_entry_id' => wp13b_entry('wallet_payout_failed')]));
    });

    it('stays paid when the bank sends it back, and says so once', function (): void {
        $id = wp13b_agreed_payout();
        $back = ['returned_at' => now(), 'return_entry_id' => wp13b_entry('wallet_payout_failed')];
        schemaRefuses(wp13b_write($id, $back), 'wallet_payouts_returned_check');
        wp13b_write($id, ['status' => 'paid', 'end_entry_id' => wp13b_entry('wallet_payout_sent'), 'reference' => 'BEFTN 77', 'ended_at' => '2027-01-17 06:00+00'])();

        schemaRefuses(wp13b_write($id, ['returned_at' => now()]), 'wallet_payouts_returned_check');
        schemaAccepts(wp13b_write($id, $back));
        schemaRefuses(wp13b_write($id, ['returned_at' => now()->addDay()]), 'never change');
    });

    it('waits one at a time for one login', function (): void {
        $id = wp13b_to_account();
        $login = DB::table('wallet_payouts')->where('id', $id)->value('user_id');

        schemaRefuses(fn () => wp13b_to_account(['user_id' => $login]), 'wallet_payouts_one_open_account_unique');
        wp13b_write($id, ['status' => 'refused', 'ended_at' => now()])();
        schemaAccepts(fn () => wp13b_to_account(['user_id' => $login]));
    });

    it('needs the whole account and a time', function (array $more): void {
        schemaRefuses(fn () => wp13b_to_account($more), 'wallet_payouts_way_check');
    })->with([
        'last digits' => [['account_last4' => null]],
        'time' => [['pay_after' => null]],
        'a number of the bank' => [['gateway_refund_no' => 'R1', 'sent_at' => '2027-01-15 06:00+00']],
    ]);

    it('refuses an account without a name or number, and one that is born agreed', function (): void {
        schemaRefuses(fn () => wp13b_to_account(['account_name' => null]), 'with the whole account');
        schemaRefuses(fn () => wp13b_to_account(['account_enc' => null]), 'with the whole account');
        schemaRefuses(fn () => wp13b_to_account(['status' => 'approved', 'agreed_entry_id' => wp13b_entry()]), 'is created requested');
    });

    it('keeps its account until it has ended; then name and number may go, and the last digits stay', function (): void {
        $id = wp13b_to_account();
        $wipe = ['account_name' => null, 'account_enc' => null];

        schemaRefuses(wp13b_write($id, $wipe), 'never change');
        schemaRefuses(wp13b_write($id, ['account_enc' => 'other']), 'never change');
        wp13b_write($id, ['status' => 'refused', 'ended_at' => now()])();
        schemaRefuses(wp13b_write($id, ['account_enc' => 'other']), 'never change');
        schemaRefuses(wp13b_write($id, ['account_last4' => '0000']), 'never change');
        schemaAccepts(wp13b_write($id, $wipe));
    });
});

it('never changes whose money it was, how much, and where it goes', function (array $values): void {
    $id = wp13b_to_account();
    $values = array_map(fn (mixed $value): mixed => $value instanceof Closure ? $value() : $value, $values);

    schemaRefuses(wp13b_write($id, $values), 'never change');
})->with([
    'login' => [['user_id' => fn (): string => User::factory()->create()->id]],
    'sum' => [['amount_taka' => 1]],
    'way' => [['payment_id' => fn (): string => wp13b_card()->id]],
    'time' => [['pay_after' => '2027-01-15 06:00+00']],
]);

it('is never deleted, but for a sample login whose money came from the practice bank', function (): void {
    $reset = fn (string $id): Closure => fn () => DB::transaction(function () use ($id): void {
        DB::select("SELECT set_config('dorodi.sample_reset', 'on', true)");
        DB::table('wallet_payouts')->where('id', $id)->delete();
        DB::select("SELECT set_config('dorodi.sample_reset', '', true)");
    });
    $sample = ['is_sample' => true];
    $practice = wp13b_to_card(wp13b_card(user: $sample, gateway: 'practice'));

    schemaRefuses(fn () => DB::table('wallet_payouts')->where('id', $practice)->delete(), 'never removed');
    schemaRefuses($reset(wp13b_to_card(wp13b_card(user: $sample))), 'never removed');
    schemaRefuses($reset(wp13b_to_card(wp13b_card(gateway: 'practice'))), 'never removed');
    schemaRefuses(fn () => DB::statement('TRUNCATE wallet_payouts CASCADE'), 'refused');
    schemaAccepts($reset($practice));
    schemaAccepts($reset(wp13b_to_account(['user_id' => User::factory()->create($sample)->id])));
});

describe('a wallet corrected by hand', function (): void {
    function wp13b_adjustment(array $more = []): string
    {
        return wp13b_row('wallet_adjustments', ['user_id' => User::factory()->create()->id, 'direction' => 'up', 'amount_taka' => 200, 'reason' => 'The call broke off twice',
            'made_by' => User::factory()->kind('staff')->create()->id, 'entry_id' => wp13b_entry('wallet_adjusted'), ...$more]);
    }

    it('says how much, which way, why and who', function (array $more, string $words): void {
        schemaRefuses(fn () => wp13b_adjustment($more), $words);
    })->with([
        'nothing' => [['amount_taka' => 0], 'wallet_adjustments_amount_taka_check'],
        'sideways' => [['direction' => 'left'], 'wallet_adjustments_direction_check'],
        'no reason' => [['reason' => 'too short'], 'wallet_adjustments_reason_check'],
        'nobody' => [['made_by' => null], 'made_by'],
        'no entry' => [['entry_id' => null], 'entry_id'],
    ]);

    it('is made by three people: who asks, who agrees, who gets it', function (): void {
        [$ann, $rahima] = [User::factory()->kind('staff')->create(), User::factory()->create()];

        schemaRefuses(fn () => wp13b_adjustment(['made_by' => $rahima->id, 'user_id' => $rahima->id]), 'three people');
        schemaRefuses(fn () => wp13b_adjustment(['made_by' => $ann->id, 'agreed_by' => $ann->id]), 'three people');
        schemaRefuses(fn () => wp13b_adjustment(['agreed_by' => $rahima->id, 'user_id' => $rahima->id]), 'three people');
        schemaAccepts(fn () => wp13b_adjustment(['made_by' => $ann->id, 'agreed_by' => User::factory()->kind('staff')->create()->id, 'user_id' => $rahima->id]));
    });

    it('stays as it was written; only the words may go', function (): void {
        $id = wp13b_adjustment();

        schemaRefuses(wp13b_write($id, ['amount_taka' => 1], 'wallet_adjustments'), 'only its reason');
        schemaRefuses(wp13b_write($id, ['reason' => 'Another story altogether'], 'wallet_adjustments'), 'only its reason');
        schemaAccepts(wp13b_write($id, ['reason' => '(erased text)'], 'wallet_adjustments'));
        schemaRefuses(fn () => DB::table('wallet_adjustments')->where('id', $id)->delete(), 'never removed');
        schemaRefuses(fn () => DB::statement('TRUNCATE wallet_adjustments'), 'refused');
    });
});

describe('a hold on the money of a doctor', function (): void {
    function wp13b_hold(array $more = []): string
    {
        return wp13b_row('payout_holds', ['doctor_id' => $more['doctor_id'] ?? Doctor::factory()->create()->id, 'reason' => 'recovery_paired', 'opened_at' => now(), ...$more]);
    }

    it('stands once per doctor and reason, and is lifted with a name and a note', function (): void {
        $id = wp13b_hold();
        $doctor = DB::table('payout_holds')->where('id', $id)->value('doctor_id');
        $staff = User::factory()->kind('staff')->create()->id;
        $lift = ['lifted_at' => now(), 'lifted_by' => $staff, 'lift_note' => 'We rang the old number'];

        schemaRefuses(fn () => wp13b_hold(['doctor_id' => $doctor]), 'payout_holds_one_open_unique');
        schemaAccepts(fn () => wp13b_hold(['doctor_id' => $doctor, 'reason' => 'by_hand', 'opened_by' => $staff]));
        schemaRefuses(fn () => wp13b_hold(['reason' => 'by_hand']), 'payout_holds_opened_check');
        schemaRefuses(fn () => wp13b_hold(['reason' => 'mood']), 'payout_holds_reason_check');
        foreach (['lifted_at', 'lifted_by', 'lift_note'] as $missing) {
            schemaRefuses(wp13b_write($id, [...$lift, $missing => null], 'payout_holds'), 'payout_holds_lifted_check');
        }
        schemaRefuses(wp13b_write($id, [...$lift, 'lift_note' => 'ok'], 'payout_holds'), 'payout_holds_lifted_check');
        schemaRefuses(wp13b_write($id, ['reason' => 'by_hand', 'opened_by' => $staff], 'payout_holds'), 'only lifted, once');
        schemaAccepts(wp13b_write($id, $lift, 'payout_holds'));
        schemaRefuses(wp13b_write($id, ['lift_note' => 'Somebody else rang them'], 'payout_holds'), 'only lifted, once');
        schemaRefuses(fn () => DB::table('payout_holds')->where('id', $id)->delete(), 'never removed');
        schemaAccepts(fn () => wp13b_hold(['doctor_id' => $doctor]));
    });

    it('goes only with a sample doctor, and only while the samples are reset', function (): void {
        $of = fn (bool $isSample): string => wp13b_hold(['doctor_id' => Doctor::factory()->create(['user_id' => User::factory()->kind('doctor')->create(['is_sample' => $isSample])->id])->id]);
        [$sample, $real] = [$of(true), $of(false)];
        $remove = fn (string $id): Closure => fn () => DB::table('payout_holds')->where('id', $id)->delete();

        schemaRefuses($remove($sample), 'never removed');
        DB::statement("SET LOCAL dorodi.sample_reset = 'on'");
        schemaRefuses($remove($real), 'never removed');
        schemaRefuses(fn () => DB::statement('TRUNCATE payout_holds'), 'never removed');
        schemaAccepts($remove($sample));
        expect(DB::table('payout_holds')->pluck('id')->all())->toBe([$real]);
    });
});

describe('the account a doctor is paid to', function (): void {
    /** @return array{0: string, 1: PayoutRun} */
    function wp13b_item(array $more = []): array
    {
        $item = PayoutItem::factory()->create(['account_enc' => 'locked', 'account_last4' => '9876', ...$more]);

        return [$item->id, PayoutRun::query()->findOrFail($item->payout_run_id)];
    }

    function wp13b_paid_item(): string
    {
        [$id, $run] = wp13b_item();
        DB::table('payout_runs')->where('id', $run->id)->update(['status' => 'approved', 'approved_by' => User::factory()->kind('staff')->create()->id]);
        DB::table('payout_items')->where('id', $id)->update(['status' => 'paid', 'reference' => 'BEFTN 12', 'journal_entry_id' => wp13b_entry('payout_paid')]);

        return $id;
    }

    it('is copied once: a later change of the doctor cannot turn the payment round', function (): void {
        [$id] = wp13b_item();

        schemaRefuses(wp13b_write($id, ['account_enc' => 'other'], 'payout_items'), 'never changes');
        schemaRefuses(wp13b_write($id, ['account_last4' => '0000'], 'payout_items'), 'never changes');
        schemaRefuses(wp13b_write($id, ['account_enc' => null], 'payout_items'), 'never changes');
        schemaAccepts(wp13b_write(wp13b_paid_item(), ['account_enc' => null], 'payout_items'));
    });

    it('stays paid when the bank sends it back, and says so once', function (): void {
        [$pending] = wp13b_item();
        $back = ['returned_at' => now(), 'return_entry_id' => wp13b_entry('payout_failed')];
        schemaRefuses(wp13b_write($pending, $back, 'payout_items'), 'payout_items_returned_check');

        $id = wp13b_paid_item();
        schemaRefuses(wp13b_write($id, ['returned_at' => now()], 'payout_items'), 'payout_items_returned_check');
        schemaAccepts(wp13b_write($id, $back, 'payout_items'));
        schemaRefuses(wp13b_write($id, ['returned_at' => now()->addDay()], 'payout_items'), 'never changes');
    });
});

it('has a place for wallet money on its way that nobody knows the end of', function (): void {
    [$one, $other] = [wp13b_to_card(wp13b_card()), wp13b_to_card(wp13b_card())];
    $open = fn (?string $id): Closure => fn (): string => wp13b_row('money_differences', ['kind' => 'refund_unknown', 'wallet_payout_id' => $id, 'found_at' => now(), 'last_seen_at' => now()]);

    schemaAccepts($open($one));
    schemaAccepts($open($other));
    schemaRefuses($open($one), 'money_differences_one_open_unique');
    schemaRefuses($open(null), 'money_differences_subject_check');
});

it('keeps one living basket for one fee difference', function (): void {
    $intervention = (string) Str::uuid7();
    $basket = fn (string $status = 'open'): Checkout => Checkout::factory()->create(['purpose_type' => 'fee_difference', 'purpose_id' => $intervention, 'status' => $status]);
    $first = $basket();

    schemaRefuses(fn () => $basket(), 'checkouts_one_living_difference_unique');
    DB::table('checkouts')->where('id', $first->id)->update(['status' => 'cancelled']);
    schemaAccepts(fn () => $basket());
});

describe('the way back', function (): void {
    it('goes down, up and down again over the rows of before, and leaves no word of its own', function (): void {
        $item = PayoutItem::factory()->create();
        WithdrawalRequest::factory()->create();
        wp13b_row('money_differences', ['kind' => 'amount', 'payment_id' => wp13b_card()->id, 'found_at' => now(), 'last_seen_at' => now()]);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        $migration = require database_path('migrations/'.WP13B_MIGRATION.'.php');
        $functions = fn (): int => DB::table('pg_proc')->whereIn('proname', ['wallet_payouts_guard', 'wallet_payouts_money_guard', 'wallet_adjustments_guard', 'payout_holds_guard',
            'payout_items_account_guard'])->count();
        $indexes = fn (): string => (string) DB::table('pg_indexes')->where('indexname', 'money_differences_one_open_unique')->value('indexdef');
        $now = $indexes();

        (require database_path('migrations/'.WP13B_ON_TOP.'.php'))->down();
        $migration->down();
        expect([Schema::hasTable('wallet_payouts'), Schema::hasTable('wallet_adjustments'), Schema::hasTable('payout_holds'), Schema::hasColumn('payout_items', 'account_enc'),
            Schema::hasColumn('money_differences', 'wallet_payout_id')])->toBe([false, false, false, false, false])
            ->and($functions())->toBe(0)
            ->and($indexes())->toContain('(kind, payment_id, refund_id, settlement_row_id, ledger_account_id, invoice_id) NULLS NOT DISTINCT')
            ->and(DB::table('payout_items')->where('id', $item->id)->exists())->toBeTrue();
        schemaRefuses(fn () => wp13b_row('money_differences', ['kind' => 'amount', 'found_at' => now(), 'last_seen_at' => now()]), 'money_differences_subject_check');

        $migration->up();
        expect($functions())->toBe(5)->and($indexes())->toBe($now)->and(DB::table('money_differences')->count())->toBe(1);
        $migration->down();
        $migration->up();
    });

    it('refuses to go back over rows of its own, says how many, and changes nothing', function (Closure $rows, string $words): void {
        $rows();
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

        expect(fn () => (require database_path('migrations/'.WP13B_MIGRATION.'.php'))->down())->toThrow(RuntimeException::class, "cannot go back: {$words}");
        expect(Schema::hasTable('wallet_payouts'))->toBeTrue();
    })->with([
        'to a card, in every state' => [function (): void {
            wp13b_to_card(wp13b_card());
            $sent = wp13b_to_card(wp13b_card());
            wp13b_write($sent, ['status' => 'initiated', 'sent_at' => now(), 'gateway_refund_no' => 'R1'])();
        }, '2 payouts of wallet money; '],
        'to an account' => [fn () => wp13b_agreed_payout(), '1 payouts of wallet money; '],
        'by hand' => [fn () => wp13b_adjustment(), '1 wallets corrected by hand; '],
        'a hold' => [fn () => wp13b_hold(), '1 holds on the money of a doctor; '],
        'an account of a doctor' => [fn () => wp13b_item(), '1 payout items with their account; '],
    ]);
});
