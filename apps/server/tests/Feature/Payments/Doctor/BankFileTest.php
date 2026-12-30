<?php

declare(strict_types=1);

use App\Core\Ledger\SharedBalances;
use App\Models\User;
use App\Modules\Payments\Actions\Bank\ImportBankFile;
use App\Modules\Payments\Jobs\CheckPaymentJob;
use App\Modules\Payments\Models\MoneyDifference;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Models\SettlementImport;
use App\Modules\Payments\Models\SettlementRow;
use App\Modules\Payments\Support\BankColumns;
use App\Modules\Payments\Support\BankFile;
use App\Modules\Payments\Support\BankFileOrder;
use App\Modules\Payments\Support\PaymentProblem;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\SheetFixtures as Sheets;

/*
 * The file of the bank (plan-WP-13 decisions 41 and 43, P17): all of it or nothing, once; each line finds its payment or its refund, and what
 * does not agree stands in the list. No payment is ever changed by a file.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    Queue::fake([CheckPaymentJob::class]);
    $this->ann = OfficeFixtures::office(['FIN'], 'Ann Office');
    [$this->user, $this->person] = BookingFixtures::patient();
    $this->pay = function (string $slot): Payment {
        return Pay::paid($this->user, Pay::booked($this->user, $this->person->id, BookingFixtures::slot(CalendarFixtures::doctor(), $slot))->id);
    };
    [$this->one, $this->two] = [($this->pay)('2027-01-17 09:00'), ($this->pay)('2027-01-17 10:00')];
    // Both are paid on 15 January at noon.
    $this->read = function (array $rows, string $paid, array $order = []): SettlementImport {
        app()->forgetScopedInstances();
        unset($order['before']);
        $path = Sheets::csv([['Our bank'], ['Tran ID', 'Amount', 'Store fee', 'Date'], ...$rows]);
        $import = app(ImportBankFile::class)->handle($this->ann, new BankFileOrder(...[
            'gateway' => 'practice', 'path' => $path, 'name' => 'january.csv', 'columns' => new BankColumns('tran id', 'AMOUNT', 'Store  Fee', 'Date'),
            'from' => '2027-01-15', 'to' => '2027-01-15', 'paidPaisa' => (int) BankFile::paisa($paid), ...$order,
        ]));
        Pay::commitChecks();

        return $import;
    };
    $this->refused = function (array $rows, string $paid, array $order = []): PaymentProblem {
        $problem = Pay::problem(fn () => ($this->read)($rows, $paid, $order));
        expect(SettlementImport::query()->count())->toBe($order['before'] ?? 0)->and($problem->status)->toBe(422);

        return $problem;
    };
    $this->line = fn (Payment $payment, string $amount = '500.00', string $fee = '9.25'): array => [$payment->tran_id, $amount, $fee, '15/01/2027'];
    $this->books = fn (): array => array_map(static fn (string $code): int => app(SharedBalances::class)->of($code), ['1000-bank', '1100-gateway-clearing', '5110-gateway-fee-expense']);
    $this->differences = fn (): array => MoneyDifference::query()->orderBy('kind')->orderBy('id')->get()->map(static fn (MoneyDifference $one): array => [$one->kind, $one->status, $one->expected_paisa, $one->found_paisa])->all();
});

it('matches every line, and books what came into our account once', function (): void {
    expect(($this->books)())->toBe([0, 1000, 0]);

    $import = ($this->read)([($this->line)($this->one), ($this->line)($this->two)], '981.50');

    // 981.50 becomes 982 whole taka, the fee is the rest.
    expect(($this->books)())->toBe([982, 0, 18])->and(($this->differences)())->toBe([])
        ->and($import->refresh()->only(['row_count', 'matched_count', 'mismatch_count', 'net_paisa', 'imported_by']))
        ->toBe(['row_count' => 2, 'matched_count' => 2, 'mismatch_count' => 0, 'net_paisa' => 98_150, 'imported_by' => $this->ann->id])
        ->and($import->column_map)->toEqual(['number' => 'tran id', 'amount' => 'AMOUNT', 'fee' => 'Store  Fee', 'day' => 'Date'])
        ->and(SettlementRow::query()->orderBy('id')->get()->map(static fn (SettlementRow $row): array => [$row->payment_id, $row->match_status, $row->amount_paisa, $row->fee_paisa])->all())
        ->toBe([[$this->one->id, 'matched', 50_000, 925], [$this->two->id, 'matched', 50_000, 925]]);
});

it('takes the same file once', function (): void {
    ($this->read)([($this->line)($this->one)], '490.75');

    expect(($this->refused)([($this->line)($this->one)], '490.75', ['before' => 1])->problem)->toBe('bank_file_known')->and(($this->books)()[0])->toBe(491);
});

it('takes nothing of a file that has one wrong line, and says which', function (array $line, string $problem): void {
    $line[0] = $line[0] === 'ONE' ? $this->two->tran_id : $line[0];

    $refused = ($this->refused)([($this->line)($this->one), $line], '981.50');

    expect($refused->problem)->toBe($problem)->and($refused->facts)->toMatchArray(['line' => 4])->and($refused->field)->toBe('file')->and(($this->books)())->toBe([0, 1000, 0]);
})->with([
    'no number' => [['', '500.00', '9.25', ''], 'bank_file_line_number'],
    'a formula for a sum' => [['ONE', '=500+0', '9.25', ''], 'bank_file_line_amount'],
    'three decimals' => [['ONE', '500.125', '9.25', ''], 'bank_file_line_amount'],
    'no fee' => [['ONE', '500.00', '', ''], 'bank_file_line_fee'],
    'a fee below zero' => [['ONE', '500.00', '-1', ''], 'bank_file_line_fee'],
    'a day that never was' => [['ONE', '500.00', '9.25', '31/02/2027'], 'bank_file_line_day'],
]);

it('says which headings it found when ours are not there', function (): void {
    $refused = ($this->refused)([($this->line)($this->one)], '490.75', ['columns' => new BankColumns('Number', 'Amount', 'Store fee')]);

    expect($refused->problem)->toBe('bank_file_headings')->and($refused->facts['found'])->toBe('Tran ID, Amount, Store fee, Date');
});

it('has to add up to the sum on our bank statement, to the paisa', function (): void {
    $refused = ($this->refused)([($this->line)($this->one)], '490.76');

    expect($refused->problem)->toBe('bank_file_sum')->and($refused->field)->toBe('paid')->and($refused->facts)->toBe(['file' => '490.75', 'typed' => '490.76']);
});

it('refuses an empty file, one that is no table, and one by which nothing was paid', function (): void {
    expect(($this->refused)([], '0')->problem)->toBe('bank_file_empty')
        ->and(($this->refused)([], '1', ['path' => Sheets::file('%PDF-1.7')])->problem)->toBe('bank_file_not_a_sheet')
        ->and(($this->refused)([[$this->one->tran_id, '-500.00', '', '']], '-500')->problem)->toBe('bank_file_nothing_paid');
});

it('keeps another amount, a second line and an unknown payment apart', function (): void {
    ($this->read)([($this->line)($this->one), ($this->line)($this->one), ($this->line)($this->two, '400.00'), ['NOBODY-1', '70.00', '0', '']], '1442.25');

    expect(($this->differences)())->toBe([['amount', 'open', 50_000, 40_000], ['bank_only', 'open', 0, 7_000], ['twice', 'open', 50_000, 50_000]])
        ->and(SettlementRow::query()->orderBy('id')->pluck('match_status')->all())->toBe(['matched', 'duplicate', 'amount_mismatch', 'missing_payment'])
        ->and(Payment::query()->pluck('status')->unique()->all())->toBe(['paid']);
});

it('sees a payment again that an earlier file had with another fee', function (): void {
    ($this->read)([($this->line)($this->one)], '490.75');
    ($this->read)([($this->line)($this->one, '500.00', '9.30'), ($this->line)($this->two)], '981.45');

    expect(array_column(($this->differences)(), 0))->toBe(['ours_only', 'twice']);
});

it('takes no report a second time, however it was saved', function (Closure $again): void {
    ($this->read)([($this->line)($this->one), ($this->line)($this->two)], '981.50');
    [$rows, $order] = $again->call($this);
    $refused = ($this->refused)($rows, '981.50', [...$order, 'before' => 1]);

    expect($refused->problem)->toBe('bank_file_lines_all_known')->and($refused->field)->toBe('file')->and($refused->facts)->toMatchArray(['from' => '15/01/2027', 'to' => '15/01/2027'])
        ->and(($this->books)())->toBe([982, 0, 18])->and(SettlementRow::query()->count())->toBe(2)->and(($this->differences)())->toBe([]);
})->with([
    'with a space more' => [fn (): array => [[($this->line)($this->one), ($this->line)($this->two, ' 500.00')], []]],
    'the lines the other way round' => [fn (): array => [[($this->line)($this->two), ($this->line)($this->one)], []]],
    'as a workbook' => [fn (): array => [[], ['path' => Sheets::xlsx([['Tran ID', 'Amount', 'Store fee', 'Date'], [$this->one->tran_id, 500, 9.25, 46402], [$this->two->tran_id, 500, 9.25, '2027-01-15']])]]],
    'without its days' => [fn (): array => [[], ['path' => Sheets::csv([['Tran ID', 'Amount', 'Store fee'], [$this->one->tran_id, '500', '9.25'], [$this->two->tran_id, '500', '9.25']]), 'columns' => new BankColumns('Tran ID', 'Amount', 'Store fee')]]],
]);

it('takes nothing of a file with some lines that are in the books, and names them', function (): void {
    ($this->read)([($this->line)($this->one)], '490.75');
    $refused = ($this->refused)([($this->line)($this->two), ($this->line)($this->one)], '981.50', ['before' => 1]);

    // Line 1 is the name of the bank and line 2 the headings.
    expect($refused->problem)->toBe('bank_file_lines_known')->and($refused->facts)->toMatchArray(['lines' => '4'])->and(($this->books)()[0])->toBe(491);

    ($this->read)([($this->line)($this->two)], '490.75');
    expect(($this->books)()[0])->toBe(982);
});

it('names twenty lines at most', function (): void {
    $rows = array_map(static fn (int $n): array => ["OLD-{$n}", '10.00', '0', '15/01/2027'], range(1, 25));
    ($this->read)($rows, '250.00');

    expect(($this->refused)([...$rows, ['NEW-1', '10.00', '0', '']], '260.00', ['before' => 1])->facts['lines'])->toBe(implode(', ', range(3, 22)).' ...');
});

it('takes equal lines inside one file as what they are, and the same sum of another day too', function (): void {
    $back = [$this->two->tran_id, '-100.00', '', '15/01/2027'];
    $import = ($this->read)([($this->line)($this->one), ($this->line)($this->two), $back, $back], '781.50');
    expect($import->refresh()->row_count)->toBe(4)->and(SettlementRow::query()->where('kind', 'refund')->orderBy('repeat_no')->pluck('repeat_no')->all())->toBe([1, 2]);

    ($this->read)([['OTHER-1', '300.00', '0', '16/01/2027'], [$this->two->tran_id, '-100.00', '', '16/01/2027']], '200.00', ['from' => '2027-01-14', 'to' => '2027-01-14']);
    expect(SettlementRow::query()->where('kind', 'refund')->count())->toBe(3);
});

it('does not close a missing payment of the side of whoever sends the file: somebody else answers', function (): void {
    ($this->read)([($this->line)($this->one)], '490.75');
    $this->user->forceFill(User::factory()->withPhone()->make()->only(['phone_enc', 'phone_hash']))->save();
    Pay::samePhone($this->ann, $this->user);
    ($this->read)([($this->line)($this->two)], '490.75');

    expect(($this->differences)())->toBe([['ours_only', 'open', 50_000, 0]])->and(($this->books)()[0])->toBe(982);
});

it('asks the bank about a payment that is not paid here, and does not change it', function (): void {
    $booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 11:00'));
    $open = Payment::query()->findOrFail(Pay::start($this->user, $booking->id)->paymentId);

    ($this->read)([($this->line)($this->one), ($this->line)($this->two), ($this->line)($open)], '1472.25');

    expect(($this->differences)())->toBe([['bank_only', 'open', 0, 50_000]])->and(MoneyDifference::query()->sole()->payment_id)->toBe($open->id)
        ->and($open->refresh()->status)->not->toBe('paid');
    Queue::assertPushed(CheckPaymentJob::class, static fn (CheckPaymentJob $job): bool => $job->paymentId === $open->id);
});

it('names a payment of these days that the file does not have, until a later file has it', function (): void {
    ($this->read)([($this->line)($this->one)], '490.75');
    expect(($this->differences)())->toBe([['ours_only', 'open', 50_000, 0]])->and(MoneyDifference::query()->sole()->payment_id)->toBe($this->two->id);

    ($this->read)([($this->line)($this->two)], '490.75');
    expect(($this->differences)())->toBe([['ours_only', 'gone', 50_000, 0]]);
});

it('looks for missing payments only on the days of the file', function (): void {
    ($this->read)([($this->line)($this->one)], '490.75', ['from' => '2027-01-14', 'to' => '2027-01-14']);

    expect(($this->differences)())->toBe([]);
});

it('matches money that went back by the number of the payment or of the refund, with its sum', function (string $by): void {
    $refund = Refund::factory()->walkedTo('initiated')->create(['checkout_id' => $this->two->checkout_id, 'payment_id' => $this->two->id, 'amount_taka' => 200, 'cash_taka' => 200, 'to_send_taka' => 200,
        'reason_code' => 'complaint', 'gateway_refund_no' => 'R-77', 'gateway_refund_ref' => 'BANK-77', 'base_taka' => 200]);
    $number = ['payment' => $this->two->tran_id, 'our number' => 'R-77', 'the number of the bank' => 'BANK-77'][$by];

    ($this->read)([($this->line)($this->one), ($this->line)($this->two), [$number, '-200.00', '', '']], '781.50');

    expect(($this->differences)())->toBe([])->and(SettlementRow::query()->where('kind', 'refund')->sole()->only(['refund_id', 'match_status', 'amount_paisa']))
        ->toBe(['refund_id' => $refund->id, 'match_status' => 'matched', 'amount_paisa' => -20_000]);
})->with(['payment', 'our number', 'the number of the bank']);

it('matches money that went back also when it has arrived before the file comes', function (string $by): void {
    $refund = Refund::factory()->walkedTo('succeeded')->create(['checkout_id' => $this->two->checkout_id, 'payment_id' => $this->two->id, 'amount_taka' => 200, 'cash_taka' => 200,
        'completed_at' => $this->clock->now(), 'reason_code' => 'complaint', 'gateway_refund_no' => 'R-77', 'gateway_refund_ref' => 'BANK-77', 'base_taka' => 200]);
    $number = ['payment' => $this->two->tran_id, 'our number' => 'R-77', 'the number of the bank' => 'BANK-77'][$by];

    ($this->read)([($this->line)($this->one), ($this->line)($this->two), [$number, '-200.00', '', '']], '781.50');

    expect(($this->differences)())->toBe([])->and(SettlementRow::query()->where('kind', 'refund')->sole()->only(['refund_id', 'match_status', 'amount_paisa']))
        ->toBe(['refund_id' => $refund->id, 'match_status' => 'matched', 'amount_paisa' => -20_000]);
})->with(['payment', 'our number', 'the number of the bank']);

it('expects only the part for the card when the rest went into the wallet', function (): void {
    Pay::wallet($this->user->id, 120);
    $mixed = Pay::paid($this->user, Pay::booked($this->user, $this->person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 11:00'))->id, true, 380);
    expect($mixed->amount_taka)->toBe(380);
    Refund::factory()->walkedTo('succeeded')->create(['checkout_id' => $mixed->checkout_id, 'payment_id' => $mixed->id, 'amount_taka' => 500, 'cash_taka' => 380, 'wallet_taka' => 120,
        'completed_at' => $this->clock->now(), 'reason_code' => 'complaint', 'gateway_refund_no' => 'R-78', 'base_taka' => 500]);

    ($this->read)([($this->line)($this->one), ($this->line)($this->two), ($this->line)($mixed, '380.00'), ['R-78', '-380.00', '', '']], '972.25');

    expect(($this->differences)())->toBe([])->and(SettlementRow::query()->where('kind', 'refund')->sole()->match_status)->toBe('matched');
});

it('shows a refund that came to nothing for us and that the bank has paid all the same', function (): void {
    $about = ['checkout_id' => $this->two->checkout_id, 'payment_id' => $this->two->id, 'amount_taka' => 200, 'cash_taka' => 200, 'reason_code' => 'complaint', 'base_taka' => 200];
    $failed = Refund::factory()->walkedTo('failed')->create([...$about, 'gateway_refund_no' => 'R-1', 'gateway_refund_ref' => 'BANK-1']);
    $next = Refund::factory()->walkedTo('succeeded')->create([...$about, 'completed_at' => $this->clock->now(), 'gateway_refund_no' => 'R-2', 'gateway_refund_ref' => 'BANK-2', 'retry_of_id' => $failed->id]);

    ($this->read)([($this->line)($this->one), ($this->line)($this->two), ['BANK-2', '-200.00', '', ''], ['BANK-1', '-200.00', '', '']], '581.50');

    expect(($this->differences)())->toBe([['refund_amount', 'open', 0, -20_000]])
        ->and(SettlementRow::query()->where('kind', 'refund')->orderBy('id')->get()->map(static fn (SettlementRow $row): array => [$row->refund_id, $row->match_status])->all())
        ->toBe([[$next->id, 'matched'], [$failed->id, 'amount_mismatch']]);
});

it('matches our number of an earlier try when the bank paid that one late', function (): void {
    // RecordRefundAnswer::arrivedEarlier: the follower ended with the number that the bank gave to the first try.
    $about = ['checkout_id' => $this->two->checkout_id, 'payment_id' => $this->two->id, 'amount_taka' => 200, 'cash_taka' => 200, 'reason_code' => 'complaint', 'base_taka' => 200, 'gateway_refund_ref' => 'BANK-1'];
    $first = Refund::factory()->walkedTo('failed')->create([...$about, 'gateway_refund_no' => 'R-1']);
    $next = Refund::factory()->walkedTo('succeeded')->create([...$about, 'completed_at' => $this->clock->now(), 'gateway_refund_no' => 'R-2', 'retry_of_id' => $first->id]);

    ($this->read)([($this->line)($this->one), ($this->line)($this->two), ['R-1', '-200.00', '', '']], '781.50');

    expect(($this->differences)())->toBe([])->and(SettlementRow::query()->where('kind', 'refund')->sole()->only(['refund_id', 'match_status']))
        ->toBe(['refund_id' => $next->id, 'match_status' => 'matched']);
});

it('shows money that went back and that we never sent', function (): void {
    ($this->read)([($this->line)($this->one), ($this->line)($this->two), [$this->two->tran_id, '-200.00', '', '']], '781.50');

    expect(($this->differences)())->toBe([['refund_amount', 'open', 0, -20_000]]);
});

it('reads a sum as a person writes it', function (string $text, ?int $paisa): void {
    expect(BankFile::paisa($text))->toBe($paisa);
})->with([['1,250.50', 125_050], ['1,25,000', 12_500_000], ['500', 50_000], ['500.5', 50_050], ['500.5000', 50_050], ['-0.01', -1], ['0', 0], ['1.234', null], ['=5', null], ['5e3', null], ['', null], ['৳500', null], ['1,2,3', null]]);

it('moves no row of a file that is in the books', function (): void {
    $import = ($this->read)([($this->line)($this->one)], '490.75');

    expect(fn () => DB::table('settlement_imports')->where('id', $import->id)->update(['net_paisa' => 1]))->toThrow(QueryException::class);
});
