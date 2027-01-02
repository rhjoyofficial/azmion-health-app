<?php

declare(strict_types=1);

use App\Core\Ledger\BalanceAudit;
use App\Core\Sample\SampleAction;
use App\Core\Sample\SampleRunFailed;
use App\Core\Sample\SampleRunner;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Payments\Actions\Checkout\DecideHeldPayment;
use App\Modules\Payments\Actions\Payouts\PayItem;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\DoctorEarning;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Models\SettlementImport;
use App\Modules\Payments\Models\SettlementRow;
use App\Modules\Payments\Models\WalletAdjustment;
use App\Modules\Payments\Models\WalletPayout;
use App\Modules\Payments\Support\Postings;
use App\Modules\Payments\Support\WalletBalance;
use App\Modules\Perks\Models\InviteRedemption;
use App\Modules\Perks\Models\LoyaltyStatus;
use App\Modules\Perks\Models\TokenHold;
use App\Modules\Perks\Models\TokenLot;
use App\Modules\Perks\Support\InviteCodes;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\DoctorMoneyFixtures as Earn;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PerkFixtures as Perks;
use Tests\Support\ReviewPages;
use Tests\Support\SslCommerzFake as Bank;
use Tests\Support\SumsFixtures as Sums;

/*
 * The sample money (plan-WP-13, "Sample data"): made by the Actions and the practice bank, there for whoever tries the pages, and after a
 * reset gone without a trace in any balance. A real person's money, and money of the real bank, stays whatever happens.
 */

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    Storage::fake('local');
    $this->seed(DatabaseSeeder::class);
    $this->run = function (SampleAction $action): void {
        app()->forgetScopedInstances();
        app(SampleRunner::class)->run($action);
        Pay::commitChecks();
    };
    $this->login = fn (string $code): User => User::query()->where('email', strtolower($code).'@sample.dorodi.invalid')->sole();
    /** @return array<string, int> balance of every account by code and owner, without those at 0 */
    $this->balances = fn (): array => DB::table('ledger_accounts as a')->join('ledger_balances as b', 'b.account_id', '=', 'a.id')->where('b.balance', '<>', 0)->orderBy('a.code')->orderBy('a.owner_id')
        ->selectRaw("a.code || coalesce(' ' || a.owner_id::text, '') AS account, b.balance")->pluck('balance', 'account')->map(fn ($n): int => (int) $n)->all();
    $this->rows = fn (): array => array_filter(array_map(fn (string $table): int => DB::table($table)->count(), array_combine(MSAMPLE_TABLES, MSAMPLE_TABLES)));
});

const MSAMPLE_TABLES = ['checkouts', 'checkout_lines', 'payments', 'payment_events', 'refunds', 'refund_requests', 'patient_dues', 'invoices', 'money_approvals', 'money_differences', 'doctor_earnings', 'wallet_adjustments', 'wallet_payouts'];

afterEach(fn () => ReviewPages::sweep());

it('gives the pages what somebody wants to try: paid, given back, held, a wrong sum, one that came twice, a request, and a wallet', function (): void {
    ($this->run)(SampleAction::Seed);
    $of = fn (string $code): array => Payment::query()->whereHas('checkout', fn ($basket) => $basket->where('payer_user_id', ($this->login)($code)->id))->orderBy('status')->pluck('status')->all();

    expect($of('PAT'))->toContain('paid')->and($of('CG'))->toContain('paid')
        ->and(DB::table('payments')->where('status', 'on_hold')->orderBy('hold_reason')->pluck('hold_reason')->all())->toBe(['amount', 'risk'])
        ->and(DB::table('payments')->whereNotNull('unused_reason')->pluck('unused_reason')->all())->toContain('paid_twice')
        ->and(DB::table('payments')->where('gateway', '<>', 'practice')->count())->toBe(0)
        ->and(Refund::query()->count())->toBeGreaterThanOrEqual(3)
        ->and(DB::table('refund_requests')->where('status', 'open')->count())->toBe(1)
        ->and(DB::table('money_differences')->where('kind', 'amount')->where('status', 'open')->count())->toBe(1)
        // The patient has something in the wallet and wants a part of it on an account.
        ->and(DB::table('wallet_payouts')->where('user_id', ($this->login)('PAT')->id)->get(['payment_id', 'status', 'amount_taka'])->map(fn (object $row): array => (array) $row)->all())
        ->toBe([['payment_id' => null, 'status' => 'requested', 'amount_taka' => 200]])
        ->and(app(WalletBalance::class)->free(($this->login)('PAT')->id))->toBeGreaterThanOrEqual(100)
        // Every paid consult has a basket behind it, and the books agree with themselves.
        ->and(DB::table('bookings as b')->join('persons as p', 'p.id', '=', 'b.person_id')->where('b.status', 'confirmed')->whereNotNull('b.checkout_id')->count())->toBeGreaterThanOrEqual(4)
        ->and(app(BalanceAudit::class)->differences())->toBe([])->and(Sums::found())->toBe(Sums::nothing());
});

it('adds nothing at a second seed, also on a later day', function (): void {
    ($this->run)(SampleAction::Seed);
    $before = [($this->rows)(), ($this->balances)()];
    $this->clock->advance('3 days');
    ($this->run)(SampleAction::Seed);

    expect([($this->rows)(), ($this->balances)()])->toBe($before);
});

it('goes away after the pages were used, every balance is what it was, and it comes back', function (): void {
    // Real money in the books beside the samples.
    $real = Person::factory()->create(['is_sample' => false, 'user_id' => User::factory()->create(['is_sample' => false])->id]);
    $basket = Checkout::factory()->paid()->create(['person_id' => $real->id, 'payer_user_id' => $real->user_id]);
    $payment = Payment::factory()->paid()->create(['checkout_id' => $basket->id, 'amount_taka' => $basket->total_taka, 'gateway' => 'sslcommerz']);
    Pay::wallet((string) $real->user_id, 750);
    $before = [($this->balances)(), ($this->rows)()];

    ($this->run)(SampleAction::Seed);
    $seeded = ($this->rows)();
    $held = Payment::query()->where('hold_reason', 'risk')->sole();
    app()->forgetScopedInstances();
    app(DecideHeldPayment::class)->release(($this->login)('FIN'), $held->id, 'The bank said it is their own card.');
    Pay::commitChecks();
    expect($held->refresh()->status)->toBe('paid')->and(($this->balances)())->not->toBe($before[0]);

    ($this->run)(SampleAction::Reset);
    expect(($this->balances)())->toBe($before[0])->and(($this->rows)())->toBe($before[1])->and($payment->refresh()->status)->toBe('paid')
        ->and(app(BalanceAudit::class)->differences())->toBe([])
        ->and((string) DB::scalar("SELECT coalesce(current_setting('dorodi.sample_reset', true), '')"))->toBe('')
        ->and(Sums::found())->toBe(Sums::nothing());

    ($this->run)(SampleAction::Seed);
    foreach ($seeded as $table => $count) {
        expect(($this->rows)()[$table])->toBe($count, $table);
    }
});

it('takes wallet money out, a wallet corrected by hand and a hold on a sample doctor with it, and leaves those of real people', function (): void {
    ($this->run)(SampleAction::Seed);
    $before = ($this->balances)();
    $made = function (string $userId, string $doctorId): void {
        Pay::wallet($userId, 500);
        app(Postings::class)->walletPayoutAgreed(WalletPayout::factory()->create(['user_id' => $userId])->id, $userId, 300);
        $entryId = app(Postings::class)->goodwill($id = (string) Str::uuid7(), $userId, 200, ($this->login)('FIN')->id);
        WalletAdjustment::factory()->create(['id' => $id, 'user_id' => $userId, 'entry_id' => $entryId]);
        DB::table('payout_holds')->insert(['doctor_id' => $doctorId, 'reason' => 'recovery_paired', 'opened_at' => $this->clock->now()]);
    };
    $real = User::factory()->create(['is_sample' => false]);
    // The doctor of the factory is a sample one.
    $made($real->id, Doctor::factory()->create(['user_id' => User::factory()->kind('doctor')->create(['is_sample' => false])->id])->id);
    $kept = ($this->balances)();
    // The caregiver: the patient has a wallet of the samples already.
    $made(($this->login)('CG')->id, (string) DB::table('doctors as d')->join('users as u', 'u.id', '=', 'd.user_id')->where('u.is_sample', true)->orderBy('d.id')->value('d.id'));

    ($this->run)(SampleAction::Reset);
    expect(DB::table('wallet_payouts')->pluck('user_id')->all())->toBe([$real->id])->and(DB::table('wallet_adjustments')->pluck('user_id')->all())->toBe([$real->id])
        ->and(DB::table('payout_holds')->count())->toBe(1)
        ->and(($this->balances)()["2200-patient-wallet {$real->id}"])->toBe($kept["2200-patient-wallet {$real->id}"])
        ->and(app(BalanceAudit::class)->differences())->toBe([])->and($before)->not->toBe($kept);
});

it('takes the hours, the payouts of sample doctors and the files of the practice bank with it, and leaves those of real doctors and of the real bank', function (): void {
    ($this->run)(SampleAction::Seed);
    $made = function (string $doctorId, string $gateway, User $one, User $two): void {
        $books = app(Postings::class);
        $id = (string) Str::uuid7();
        DoctorEarning::query()->forceCreate(['id' => $id, 'doctor_id' => $doctorId, 'kind' => 'shift', 'duty_shift_id' => DutyShift::factory()->create()->id, 'share_taka' => 1500,
            'earned_at' => $this->clock->now(), 'posted_entry_id' => $books->shiftPay($id, $doctorId, 1500), 'released_at' => $this->clock->now(), 'released_entry_id' => $books->earningsReleased($id, $doctorId, 1500)]);
        Earn::account($doctorId);
        $item = Earn::sent($one, $two, Earn::approved($one, $doctorId, 1200));
        app(PayItem::class)->handle($one, $item->id, 'BANK-1');
        $file = SettlementImport::factory()->create(['gateway' => $gateway, 'imported_by' => $one->id, 'net_paisa' => 9_800]);
        SettlementRow::factory()->create(['import_id' => $file->id]);
        $file->update(['journal_entry_id' => $books->bankPaidUs($file->id, '1100-gateway-clearing', 98, 2)]);
    };
    // The doctor of the factory is a sample one.
    $real = Doctor::factory()->create(['user_id' => User::factory()->kind('doctor')->create(['is_sample' => false])->id])->id;
    $made($real, 'sslcommerz', OfficeFixtures::office(['FIN'], 'Ann Office'), OfficeFixtures::office(['ADM'], 'Ben Office'));
    $sample = (string) DB::table('doctors as d')->join('users as u', 'u.id', '=', 'd.user_id')->where('u.is_sample', true)->orderBy('d.id')->value('d.id');
    $made($sample, 'practice', ($this->login)('FIN'), ($this->login)('ADM'));

    ($this->run)(SampleAction::Reset);

    foreach (['withdrawal_requests', 'payout_items', 'doctor_earnings'] as $table) {
        expect(DB::table($table)->pluck('doctor_id')->all())->toBe([$real], $table);
    }
    expect(DB::table('payout_runs')->pluck('status')->all())->toBe(['paid'])->and(DB::table('settlement_imports')->pluck('gateway')->all())->toBe(['sslcommerz'])->and(DB::table('settlement_rows')->count())->toBe(1)
        ->and(array_filter(($this->balances)(), static fn (string $account): bool => str_contains($account, 'doctor'), ARRAY_FILTER_USE_KEY))->toBe(["2110-doctor-payable-available {$real}" => 300])
        ->and(app(BalanceAudit::class)->differences())->toBe([]);
});

it('keeps the login of whoever asked for another limit, and of whoever agreed: that proof is never deleted', function (): void {
    ($this->run)(SampleAction::Seed);
    [$asked, $agreed] = [($this->login)('ADM'), ($this->login)('FIN')];
    $limit = MoneyApproval::factory()->create(['kind' => 'setting_value', 'beneficiary_user_id' => null, 'payload' => ['key' => 'x', 'value' => 1], 'requested_by' => $asked->id]);
    $limit->update(['status' => 'refused', 'decided_by' => $agreed->id, 'decided_at' => $this->clock->now()]);
    ($this->run)(SampleAction::Reset);

    expect($limit->refresh()->requested_by)->toBe($asked->id)->and(User::query()->whereKey([$asked->id, $agreed->id])->pluck('status')->unique()->all())->toBe(['locked'])
        ->and(DB::table('user_roles')->whereIn('user_id', [$asked->id, $agreed->id])->whereNull('revoked_at')->count())->toBe(0);
});

it('reverses every entry once and deletes none', function (): void {
    ($this->run)(SampleAction::Seed);
    $entries = DB::table('journal_entries')->count();
    ($this->run)(SampleAction::Reset);

    expect(DB::table('journal_entries')->count())->toBe(2 * $entries)->and(DB::table('journal_entries')->whereNotNull('reverses_entry_id')->count())->toBe($entries);
});

it('stops with the numbers of the bookings when the money went to the real bank, and takes nothing away', function (): void {
    ($this->run)(SampleAction::Seed);
    $payment = Payment::query()->where('status', 'paid')->whereNull('unused_reason')->orderBy('id')->firstOrFail();
    // One try at the real bank is enough, also one that failed.
    Payment::factory()->create(['checkout_id' => $payment->checkout_id, 'status' => 'failed', 'gateway' => 'sslcommerz']);
    $number = (string) DB::table('bookings')->where('checkout_id', $payment->checkout_id)->value('number');
    $before = [($this->rows)(), ($this->balances)(), DB::table('bookings')->count()];
    $why = null;
    try {
        app(SampleRunner::class)->run(SampleAction::Reset);
    } catch (SampleRunFailed $e) {
        $why = (string) $e->getPrevious()?->getMessage();
    }

    expect($why)->toContain('Nothing was removed')->toContain('1 booking')->toContain($number)
        ->and([($this->rows)(), ($this->balances)(), DB::table('bookings')->count()])->toBe($before);
});

it('stands without money where the test system of the real bank is used, and asks that bank nothing', function (): void {
    $bank = Bank::boot();
    ($this->run)(SampleAction::Seed);

    // The one request is no money: a step of the samples that a second person has agreed to (plan-WP-14).
    expect(($this->rows)())->toBe(['money_approvals' => 1])->and(DB::table('money_approvals')->value('kind'))->toBe('step_terms')->and(DB::table('bookings')->where('status', 'confirmed')->count())->toBeGreaterThan(20);
    expect($bank->calls)->toBe([]);
});

it('takes the tokens, steps and invites of sample people with it, and leaves those of real ones', function (): void {
    $real = User::factory()->create(['is_sample' => false]);
    $kept = Perks::tokens($real->id, 700);
    ($this->run)(SampleAction::Seed);
    [$pat, $friend] = [($this->login)('PAT'), ($this->login)('CG')];
    Perks::tokens($pat->id, 1000);
    $lot = Perks::tokens($pat->id, 2400);
    $basket = Checkout::factory()->create(['person_id' => Person::query()->where('user_id', $pat->id)->sole()->id, 'payer_user_id' => $pat->id, 'token_discount_taka' => 20, 'tokens_per_taka_snapshot' => 120,
        'tokens_spent' => 2400, 'total_taka' => 480, 'status' => 'awaiting_payment']);
    TokenHold::query()->create(['checkout_id' => $basket->id, 'lot_id' => $lot->id, 'tokens' => 2400]);
    LoyaltyStatus::factory()->create(['user_id' => $pat->id, 'tier_id' => null]);
    InviteRedemption::factory()->create(['invite_code_id' => InviteCodes::of($pat->id)->id, 'invitee_user_id' => $friend->id]);
    Pay::commitChecks();

    ($this->run)(SampleAction::Reset);
    expect(TokenLot::query()->pluck('id')->all())->toBe([$kept->id])->and(Perks::tokenBook())->toBe(['T1000' => 700, 'T2000' => 700])
        ->and(array_map(static fn (string $table): int => DB::table($table)->count(), ['token_holds', 'loyalty_status', 'invite_redemptions', 'invite_codes']))->toBe([0, 0, 0, 0])
        ->and(app(BalanceAudit::class)->differences())->toBe([]);

    // Without the door the tokens of anybody stay, also of a sample login.
    ($this->run)(SampleAction::Seed);
    $again = Perks::tokens(($this->login)('PAT')->id, 100);
    Pay::commitChecks();
    expect(static fn () => DB::transaction(static fn () => $again->delete()))->toThrow(QueryException::class, 'table token_lots: DELETE refused');
});
