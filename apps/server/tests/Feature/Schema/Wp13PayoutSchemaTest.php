<?php

declare(strict_types=1);

use App\Core\Ledger\EntryKind;
use App\Models\User;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Payments\Models\DoctorEarning;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PayoutItem;
use App\Modules\Payments\Models\PayoutRun;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Models\SettlementImport;
use App\Modules\Payments\Models\SettlementRow;
use App\Modules\Payments\Models\WithdrawalRequest;
use Carbon\CarbonImmutable;
use Database\Factories\Payments\PatientDueFactory;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\IndexPlan;
use Tests\Support\PayFixtures as Pay;

/*
 * The database rules of migration 013025 (plan-WP-13 decisions 37, 40, 41, 43): the money of the doctors never passes through the hands of
 * the one who gets it, an approved batch is not taken back as a whole, and the file of the bank counts once, in paisa.
 */

function wp13c_migration(): object
{
    return require database_path('migrations/2026_12_24_013025_guard_payouts_and_extend_bank_files.php');
}

/** The login of the doctor of this item or request. */
function wp13c_login(string $doctorId): User
{
    return User::query()->findOrFail(Doctor::query()->findOrFail($doctorId)->user_id);
}

/** A staff login of the same human: another account, the same phone number. */
function wp13c_same_human(User $user): User
{
    $user->phone_hash === null && $user->forceFill(User::factory()->withPhone()->make()->only(['phone_enc', 'phone_hash']))->save();
    $other = User::factory()->withPhone()->create(['account_kind' => 'staff']);
    Pay::samePhone($other, $user);

    return $other;
}

/** An item in a batch that somebody else approved. */
function wp13c_approved_item(): PayoutItem
{
    $item = PayoutItem::factory()->create();
    PayoutRun::query()->findOrFail($item->payout_run_id)->update(['status' => 'approved', 'approved_by' => User::factory()->create()->id]);

    return $item->refresh();
}

/** @return array<string, mixed> what an item needs to be paid */
function wp13c_paid(?string $by = null): array
{
    return ['status' => 'paid', 'reference' => 'BANK-123', 'journal_entry_id' => PatientDueFactory::sampleEntryId(EntryKind::PayoutPaid),
        'marked_by' => $by ?? User::factory()->create()->id, 'marked_at' => CarbonImmutable::now()];
}

describe('nobody handles their own payout (decision 40)', function (): void {
    it('refuses a batch that its own doctor makes, by login and by phone number', function (bool $sameLogin): void {
        $request = WithdrawalRequest::factory()->approved()->create();
        $login = wp13c_login($request->doctor_id);
        $run = PayoutRun::factory()->create(['created_by' => ($sameLogin ? $login : wp13c_same_human($login))->id]);

        schemaRefuses(fn () => PayoutItem::factory()->create(['payout_run_id' => $run->id, 'withdrawal_request_id' => $request->id]), 'in which their own money sits');
        schemaAccepts(fn () => PayoutItem::factory()->create(['withdrawal_request_id' => $request->id]));
    })->with(['the same login' => true, 'another login with the same phone' => false]);

    it('refuses an approval by a doctor whose money sits in the batch', function (bool $sameLogin): void {
        $item = PayoutItem::factory()->create();
        PayoutItem::factory()->create(['payout_run_id' => $item->payout_run_id]);
        $login = wp13c_login($item->doctor_id);
        $run = PayoutRun::query()->findOrFail($item->payout_run_id);

        schemaRefuses(fn () => $run->refresh()->update(['status' => 'approved', 'approved_by' => ($sameLogin ? $login : wp13c_same_human($login))->id]), 'in which their own money sits');
        schemaAccepts(fn () => $run->refresh()->update(['status' => 'approved', 'approved_by' => User::factory()->create()->id]));
    })->with(['the same login' => true, 'another login with the same phone' => false]);

    it('refuses an approval by the maker with another login of the same phone', function (): void {
        $run = PayoutRun::factory()->create();
        $again = wp13c_same_human(User::query()->findOrFail($run->created_by));

        schemaRefuses(fn () => $run->refresh()->update(['status' => 'approved', 'approved_by' => $again->id]), 'whoever made it does not approve it');
    });

    it('refuses that the doctor marks the own item, and never changes who marked it', function (): void {
        $item = wp13c_approved_item();
        $login = wp13c_login($item->doctor_id);

        schemaRefuses(fn () => $item->refresh()->update(wp13c_paid($login->id)), 'in which their own money sits');
        schemaRefuses(fn () => $item->refresh()->update(wp13c_paid(wp13c_same_human($login)->id)), 'in which their own money sits');
        schemaAccepts(fn () => $item->refresh()->update(wp13c_paid()));
        schemaRefuses(fn () => $item->refresh()->update(['marked_by' => User::factory()->create()->id]), 'who marked it never changes');
    });

    it('refuses a decision about the own request', function (string $status): void {
        $request = WithdrawalRequest::factory()->create();
        $login = wp13c_login($request->doctor_id);
        $values = $status === 'approved' ? ['approval_entry_id' => PatientDueFactory::sampleEntryId(EntryKind::PayoutApproved)] : ['reject_reason' => 'The account is not theirs'];

        foreach ([$login, wp13c_same_human($login)] as $one) {
            schemaRefuses(fn () => $request->refresh()->update(['status' => $status, 'decided_by' => $one->id, 'decided_at' => CarbonImmutable::now(), ...$values]), 'nobody decides about their own money');
        }
        schemaAccepts(fn () => $request->refresh()->update(['status' => $status, 'decided_by' => User::factory()->create()->id, 'decided_at' => CarbonImmutable::now(), ...$values]));
    })->with(['approved', 'rejected']);
});

describe('the end of an item and of a batch', function (): void {
    it('wants the entry of every item that ended, and the reference of a paid one', function (): void {
        $item = wp13c_approved_item();

        schemaRefuses(fn () => $item->refresh()->update([...wp13c_paid(), 'journal_entry_id' => null]), 'payout_items_ended_check');
        schemaRefuses(fn () => $item->refresh()->update([...wp13c_paid(), 'reference' => null]), 'payout_items_reference_check');
        schemaRefuses(fn () => $item->refresh()->update([...wp13c_paid(), 'reference' => '  ']), 'payout_items_reference_check');
        schemaRefuses(fn () => $item->refresh()->update(['status' => 'failed']), 'payout_items_ended_check');
        schemaRefuses(fn () => $item->refresh()->update([...wp13c_paid(), 'marked_at' => null]), 'payout_items_marked_check');
        schemaRefuses(fn () => $item->refresh()->update(['marked_by' => User::factory()->create()->id, 'marked_at' => CarbonImmutable::now()]), 'payout_items_marked_check');
        schemaAccepts(fn () => $item->refresh()->update(['status' => 'failed', 'journal_entry_id' => PatientDueFactory::sampleEntryId(EntryKind::PayoutFailed),
            'marked_by' => User::factory()->create()->id, 'marked_at' => CarbonImmutable::now()]));
    });

    it('takes back a draft as a whole, never an approved batch', function (): void {
        $item = wp13c_approved_item();
        $draft = PayoutRun::factory()->create();

        schemaRefuses(fn () => PayoutRun::query()->findOrFail($item->payout_run_id)->update(['status' => 'cancelled']), 'its items are marked one by one');
        schemaAccepts(fn () => $draft->refresh()->update(['status' => 'cancelled']));
    });
});

describe('the file of the bank (decision 43)', function (): void {
    it('takes the same file once', function (): void {
        $hash = random_bytes(32);
        SettlementImport::factory()->create(['file_sha256' => $hash]);

        schemaRefuses(fn () => SettlementImport::factory()->create(['file_sha256' => $hash]), 'settlement_imports_file_sha256_unique');
        schemaRefuses(fn () => SettlementImport::factory()->create(['file_sha256' => 'short']), 'settlement_imports_file_sha256_check');
        schemaAccepts(fn () => SettlementImport::factory()->create(['file_sha256' => random_bytes(32)]));
    });

    it('leaves a file alone once it is in the books, and gives each file its own entry', function (): void {
        $import = SettlementImport::factory()->create(['net_paisa' => 49_050, 'file_sha256' => random_bytes(32)]);
        $entry = PatientDueFactory::sampleEntryId(EntryKind::GatewaySettlement);
        schemaAccepts(fn () => $import->refresh()->update(['journal_entry_id' => $entry]));

        schemaRefuses(fn () => $import->refresh()->update(['net_paisa' => 1]), 'it stays as it is');
        schemaRefuses(fn () => $import->refresh()->update(['journal_entry_id' => null]), 'it stays as it is');
        schemaRefuses(fn () => $import->refresh()->delete(), 'it stays as it is');
        schemaAccepts(fn () => $import->refresh()->update(['matched_count' => 0]));
        schemaRefuses(fn () => SettlementImport::factory()->create(['journal_entry_id' => $entry]), 'settlement_imports_journal_entry_id_unique');
    });

    it('keeps the paisa of the bank and fills whole taka from them', function (int $paisa, int $fee, array $taka): void {
        $row = SettlementRow::factory()->create(['amount_taka' => null, 'fee_taka' => null, 'amount_paisa' => $paisa, 'fee_paisa' => $fee])->refresh();

        expect([$row->amount_taka, $row->fee_taka, $row->getAttribute('kind')])->toBe($taka);
    })->with([
        'a payment' => [50_000, 975, [500, 10, 'payment']],
        'below the half' => [49_949, 949, [499, 9, 'payment']],
        'a refund' => [-50_000, 0, [-500, 0, 'refund']],
    ]);

    it('gives a row of whole taka its paisa', function (): void {
        $row = SettlementRow::factory()->create(['amount_taka' => 500, 'fee_taka' => 9])->refresh();

        expect([$row->getAttribute('amount_paisa'), $row->getAttribute('fee_paisa'), $row->getAttribute('kind')])->toBe([50_000, 900, 'payment']);
    });

    it('takes a line of the bank once over all files, with or without its day', function (?string $day): void {
        $line = ['tran_id' => 'BANK-LINE-1', 'amount_taka' => null, 'fee_taka' => null, 'amount_paisa' => 50_000, 'fee_paisa' => 925, 'settled_on' => $day];
        $row = SettlementRow::factory()->create($line);

        schemaRefuses(fn () => SettlementRow::factory()->create($line), 'settlement_rows_once_unique');
        // The second of two equal lines in one file, and another fee: other lines.
        schemaAccepts(fn () => SettlementRow::factory()->create([...$line, 'import_id' => $row->import_id, 'repeat_no' => 2]));
        schemaAccepts(fn () => SettlementRow::factory()->create([...$line, 'fee_paisa' => 900]));
        schemaRefuses(fn () => SettlementRow::factory()->create([...$line, 'repeat_no' => 0]), 'settlement_rows_repeat_no_check');
    })->with(['with a day' => '2027-01-15', 'without' => null]);

    it('never changes what the bank wrote', function (array $values): void {
        $row = SettlementRow::factory()->create();

        schemaRefuses(fn () => $row->refresh()->update($values), 'what the bank wrote never changes');
        schemaAccepts(fn () => $row->refresh()->update(['resolution_note' => 'The payment came by hand']));
    })->with([[['amount_paisa' => 1]], [['fee_paisa' => 1]], [['tran_id' => 'OTHER']], [['kind' => 'refund', 'amount_paisa' => -1]], [['repeat_no' => 2]]]);

    it('refuses values outside the rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => SettlementRow::factory()->create(['amount_taka' => null, 'fee_taka' => null, 'amount_paisa' => 100, 'fee_paisa' => 0, ...$values]), $constraint);
    })->with([
        'kind' => [['kind' => 'gift'], 'settlement_rows_kind_check'],
        'a refund above zero' => [['kind' => 'refund'], 'settlement_rows_paisa_amount_check'],
        'a fee below zero' => [['fee_paisa' => -1], 'settlement_rows_paisa_fee_check'],
        'a refund that matched nothing' => [['kind' => 'refund', 'amount_paisa' => -100, 'match_status' => 'matched'], 'settlement_rows_matched_payment_check'],
    ]);

    it('matches a payment once and its refund once, side by side', function (): void {
        $payment = Payment::factory()->paid()->create();
        $refund = Refund::factory()->create();
        $row = fn (array $values): SettlementRow => SettlementRow::factory()->create(['match_status' => 'matched', ...$values]);
        $row(['payment_id' => $payment->id]);

        schemaAccepts(fn () => $row(['payment_id' => $payment->id, 'refund_id' => $refund->id, 'amount_taka' => -500]));
        schemaRefuses(fn () => $row(['refund_id' => $refund->id, 'amount_taka' => -500]), 'settlement_rows_matched_refund_unique');
        schemaRefuses(fn () => $row(['payment_id' => $payment->id]), 'settlement_rows_matched_payment_unique');
        schemaRefuses(fn () => $row(['payment_id' => Payment::factory()->paid()->create()->id, 'refund_id' => Refund::factory()->create()->id]), 'settlement_rows_subject_check');
    });
});

describe('the indexes and the way back', function (): void {
    it('finds the shares without a day of release by their index', function (): void {
        expect(IndexPlan::of("SELECT id FROM doctor_earnings WHERE kind = 'consult' AND released_at IS NULL AND release_at IS NULL AND share_taka > clawed_back_taka AND id > ? ORDER BY id LIMIT 200",
            [(string) Str::uuid7()]))->toContain('doctor_earnings_no_day_index');
    });

    it('finds the shares that two people decide about by their index', function (): void {
        expect(IndexPlan::of('SELECT id FROM doctor_earnings WHERE needs_decision_at IS NOT NULL AND released_at IS NULL AND release_at IS NULL AND share_taka > clawed_back_taka
            ORDER BY needs_decision_at, id LIMIT 51'))->toContain('doctor_earnings_needs_decision_index');
    });

    it('reads the page of one account, the newest line first, by its index', function (): void {
        expect(IndexPlan::of('SELECT id FROM journal_lines WHERE account_id = ? ORDER BY occurred_at DESC, id DESC LIMIT 51', [(string) Str::uuid7()]))
            ->toContain('journal_lines_account_newest_index');
    });

    it('opens the door of the sample reset for a sample doctor and for a file of the practice bank, and for nothing else', function (): void {
        $item = wp13c_approved_item();
        $login = wp13c_login($item->doctor_id);
        $file = SettlementImport::factory()->create(['gateway' => 'practice']);
        $entry = PatientDueFactory::sampleEntryId(EntryKind::GatewaySettlement);
        $file->update(['journal_entry_id' => $entry]);
        $gone = static function () use ($item, $file): void {
            DB::statement('SET CONSTRAINTS withdrawal_requests_payout_item_foreign DEFERRED');
            DB::table('payout_items')->where('id', $item->id)->delete();
            DB::table('withdrawal_requests')->where('id', $item->withdrawal_request_id)->delete();
            DB::table('payout_runs')->where('id', $item->payout_run_id)->delete();
            DB::table('settlement_imports')->where('id', $file->id)->delete();
        };
        schemaRefuses($gone, 'only from a draft run');
        DB::select("SELECT set_config('dorodi.sample_reset', 'on', true)");
        $login->forceFill(['is_sample' => false])->save();
        schemaRefuses($gone, 'only from a draft run');
        $login->forceFill(['is_sample' => true])->save();
        $gone();
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
        expect(DB::table('withdrawal_requests')->count())->toBe(0);
        $real = SettlementImport::factory()->create();
        $real->update(['journal_entry_id' => PatientDueFactory::sampleEntryId(EntryKind::GatewaySettlement)]);
        schemaRefuses(fn () => DB::table('settlement_imports')->where('id', $real->id)->delete(), 'it stays as it is');
    });

    it('finds the accounts of doctors that are old enough to go by their index', function (): void {
        expect(IndexPlan::of('SELECT id FROM payout_items WHERE account_enc IS NOT NULL AND marked_at <= now() ORDER BY marked_at LIMIT 500'))->toContain('payout_items_account_to_wipe_index');
    });

    it('reads the answered differences, the last answer first, by their index', function (): void {
        expect(IndexPlan::of("SELECT id FROM money_differences WHERE status <> 'open' ORDER BY solved_at DESC, id DESC LIMIT 51"))->toContain('money_differences_closed_index');
    });

    it('finds money that went back by the number of the bank', function (string $table): void {
        expect(IndexPlan::of("SELECT id FROM {$table} WHERE gateway_refund_ref = ANY(?)", ['{A1,B2}']))->toContain("{$table}_gateway_refund_ref_index");
    })->with(['refunds', 'wallet_payouts']);

    it('goes down and up again with rows of every state', function (): void {
        PayoutItem::factory()->create();
        SettlementRow::factory()->create(['amount_taka' => -500]);
        DoctorEarning::factory()->create();
        Pay::commitChecks();

        wp13c_migration()->down();
        expect(Schema::hasColumn('settlement_rows', 'amount_paisa'))->toBeFalse()->and(Schema::hasColumn('payout_items', 'marked_by'))->toBeFalse();
        wp13c_migration()->up();
        expect(DB::table('settlement_rows')->get(['kind', 'amount_paisa', 'fee_paisa'])->map(static fn (object $row): array => (array) $row)->all())
            ->toBe([['kind' => 'refund', 'amount_paisa' => -50_000, 'fee_paisa' => 900]]);
    });

    it('refuses the way back while its columns are used', function (Closure $use, string $what): void {
        $use();
        Pay::commitChecks();

        expect(fn () => wp13c_migration()->down())->toThrow(RuntimeException::class, $what);
    })->with([
        'an item that was marked' => [fn () => wp13c_approved_item()->update(wp13c_paid()), '1 payout items with the person who marked them'],
        'a question about a left share' => [fn () => MoneyApproval::factory()->create(['kind' => 'left_share']), '1 questions about a share that nobody earned'],
        'a file of the practice bank' => [fn () => SettlementImport::factory()->create(['gateway' => 'practice']), '1 files of the practice bank'],
        'a file with its sum' => [fn () => SettlementImport::factory()->create(['net_paisa' => 5]), '1 bank files with their sum'],
        'paisa' => [fn () => SettlementRow::factory()->create(['amount_taka' => null, 'amount_paisa' => 12_345]), '1 rows of a bank file with a refund or with paisa'],
    ]);
});

it('keeps the new account of a doctor who has left only while the question waits', function (): void {
    $row = MoneyApproval::factory()->create(['kind' => 'left_account', 'amount_taka' => 0, 'account_enc' => 'one']);
    expect(fn () => DB::transaction(fn () => MoneyApproval::factory()->create(['kind' => 'left_account', 'amount_taka' => 0])))->toThrow(QueryException::class, 'money_approvals_account_check')
        ->and(fn () => DB::transaction(fn () => MoneyApproval::factory()->create(['kind' => 'last_payout', 'account_enc' => 'one'])))->toThrow(QueryException::class, 'money_approvals_account_check')
        ->and(fn () => DB::transaction(fn () => $row->update(['account_enc' => 'another'])))->toThrow(QueryException::class, 'is set once')
        ->and(fn () => DB::transaction(fn () => MoneyApproval::query()->whereKey($row->id)->update(['status' => 'expired'])))->toThrow(QueryException::class, 'money_approvals_account_check');

    MoneyApproval::query()->whereKey($row->id)->update(['status' => 'expired', 'account_enc' => null]);
    expect($row->refresh()->status)->toBe('expired');
});
