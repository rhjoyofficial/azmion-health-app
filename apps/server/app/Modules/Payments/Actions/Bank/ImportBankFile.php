<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Bank;

use App\Core\Audit\AuditLogger;
use App\Core\Files\FileStore;
use App\Core\Files\ObjectPath;
use App\Core\Ledger\LedgerAccounts;
use App\Core\Sheets\SheetReader;
use App\Core\Time\Clock;
use App\Core\Time\DateFormat;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Payments\Enums\DifferenceKind;
use App\Modules\Payments\Gateway\GatewayBinding;
use App\Modules\Payments\Jobs\CheckPaymentJob;
use App\Modules\Payments\Models\MoneyDifference;
use App\Modules\Payments\Models\SettlementImport;
use App\Modules\Payments\Models\SettlementRow;
use App\Modules\Payments\Support\BankFile;
use App\Modules\Payments\Support\BankFileOrder;
use App\Modules\Payments\Support\Differences;
use App\Modules\Payments\Support\DifferenceSides;
use App\Modules\Payments\Support\KnownBankLines;
use App\Modules\Payments\Support\MatchBankRows;
use App\Modules\Payments\Support\OwnSide;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Payments\Support\Postings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Takes a file of the bank into the books (plan-WP-13 decision 43, P17): all of it or nothing, once, with one entry for what came into our bank
 * account. Each line finds its payment or refund; what does not agree stands in the list of differences, and changes no payment.
 */
final readonly class ImportBankFile
{
    /** One file after the other: two at once could both match the same payment, or both bring the same lines. */
    private const string LOCK = '1000-bank';

    /** So many lines are named when a file has some that we know. */
    private const int NAMED = 20;

    private const int AT_ONCE = 500;

    public function __construct(
        private SheetReader $sheets,
        private FileStore $files,
        private GatewayBinding $gateways,
        private Postings $postings,
        private Differences $differences,
        private AuditLogger $audit,
        private Clock $clock,
        private KnownBankLines $known,
        private LedgerAccounts $accounts,
        private DifferenceSides $sides,
        private OwnSide $ownSide,
    ) {}

    /** @throws PaymentProblem bank_file_* (422) on the field that is wrong */
    public function handle(User $by, BankFileOrder $order): SettlementImport
    {
        $hash = hash_file('sha256', $order->path, true) ?: throw new PaymentProblem('bank_file_not_a_sheet', 422, 'file');
        $this->assertNew($hash);
        $file = BankFile::read($this->sheets, $order->path, $order->columns);
        if ($file->netPaisa() !== $order->paidPaisa) {
            throw new PaymentProblem('bank_file_sum', 422, 'paid', ['file' => self::taka($file->netPaisa()), 'typed' => self::taka($order->paidPaisa)]);
        }
        if ($file->netPaisa() <= 0) {
            throw new PaymentProblem('bank_file_nothing_paid', 422, 'file');
        }
        $this->assertNoKnownLines($file);
        $id = (string) Str::uuid7();
        $stored = $this->files->storeGenerated(ObjectPath::bankFile(), (string) file_get_contents($order->path), 'application/octet-stream', $order->name, createdBy: $by->id, isAsItCame: true);

        return DB::transaction(function () use ($by, $order, $file, $hash, $id, $stored): SettlementImport {
            $this->accounts->hold(self::LOCK);
            $this->assertNew($hash);
            $this->assertNoKnownLines($file);
            $import = SettlementImport::query()->create([
                'id' => $id, 'gateway' => $order->gateway, 'period_start' => $order->from, 'period_end' => $order->to, 'file_id' => $stored->id, 'imported_by' => $by->id,
                'row_count' => count($file->rows), 'matched_count' => 0, 'mismatch_count' => 0, 'column_map' => $order->columns->toArray(), 'file_sha256' => $hash, 'net_paisa' => $file->netPaisa(),
            ]);
            $matched = $this->rows($by, $import, $file);
            $this->missing($order);
            // The hot accounts of the company come last. Whole taka in the books: the bank half up, the fee is the rest.
            $bankTaka = self::halfUp($file->netPaisa());
            $entryId = $this->postings->bankPaidUs($import->id, $this->gateways->for($order->gateway)->clearingAccount(), $bankTaka, self::halfUp($file->grossPaisa()) - $bankTaka);
            $import->forceFill(['journal_entry_id' => $entryId, 'matched_count' => $matched, 'mismatch_count' => count($file->rows) - $matched])->save();
            $this->audit->audit('bank_file.imported', $import, after: ['row_count' => $import->row_count, 'matched_count' => $matched, 'mismatch_count' => $import->mismatch_count, 'bank_taka' => $bankTaka]);

            return $import;
        }, 3);
    }

    /** @return int how many lines found their other side */
    private function rows(User $by, SettlementImport $import, BankFile $file): int
    {
        // Two equal lines in one file are two payments of the bank. The database counts them, so that no line gets in twice.
        $repeats = [];
        $match = new MatchBankRows;
        $matched = 0;
        $now = $this->clock->now()->utc()->format('Y-m-d H:i:s.uP');
        foreach (array_chunk($file->rows, self::AT_ONCE) as $some) {
            $answers = array_map(static fn (array $one): array => [(string) Str::uuid7(), $one], $match->of($import->gateway, $some));
            SettlementRow::query()->insert(array_map(static function (array $answer) use (&$repeats, $import, $now): array {
                $row = $answer[1]['row'];
                $line = "{$row->number}|{$row->amountPaisa}|{$row->feePaisa}|{$row->day}";
                $repeats[$line] = ($repeats[$line] ?? 0) + 1;

                return [
                    'id' => $answer[0], 'import_id' => $import->id, 'tran_id' => $answer[1]['row']->number, 'kind' => $answer[1]['row']->isRefund() ? 'refund' : 'payment',
                    'amount_paisa' => $answer[1]['row']->amountPaisa, 'fee_paisa' => $answer[1]['row']->feePaisa, 'settled_on' => $answer[1]['row']->day, 'payment_id' => $answer[1]['payment_id'],
                    'refund_id' => $answer[1]['refund_id'], 'wallet_payout_id' => $answer[1]['wallet_payout_id'], 'match_status' => $answer[1]['status'], 'repeat_no' => $repeats[$line], 'created_at' => $now, 'updated_at' => $now,
                ];
            }, $answers));
            $equal = [];
            foreach ($answers as [$rowId, $one]) {
                if ($one['kind'] === null) {
                    $matched++;
                    if ($one['refund_id'] === null && $one['wallet_payout_id'] === null && $one['payment_id'] !== null) {
                        $equal[] = $one['payment_id'];
                    }
                } elseif ($one['isOpenHere'] && $one['payment_id'] !== null) {
                    // The bank has it and we do not: the check settles it by itself, and the next night closes this row.
                    $this->differences->see($one['kind'], ['payment_id' => $one['payment_id']], 0, $one['row']->amountPaisa);
                    CheckPaymentJob::dispatch($one['payment_id'])->afterCommit();
                } else {
                    $this->differences->see($one['kind'], ['settlement_row_id' => $rowId], $one['expected'], $one['row']->amountPaisa);
                }
            }
            $this->closeMissing($by, $equal);
        }

        return $matched;
    }

    /**
     * The bank has paid what was missing. For a payment of the side of whoever sends the file the difference stays open: somebody else answers.
     *
     * @param  list<string>  $paymentIds
     */
    private function closeMissing(User $by, array $paymentIds): void
    {
        $open = MoneyDifference::query()->where('kind', DifferenceKind::OursOnly->value)->where('status', 'open')->whereIn('payment_id', $paymentIds)->get(['id', 'payment_id']);
        $sides = array_filter($this->sides->of($open));
        $own = $this->ownSide->of($by, $sides);
        $close = $open->reject(static fn (MoneyDifference $one): bool => isset($sides[$one->id]) && $own[OwnSide::key(...$sides[$one->id])])->pluck('payment_id')->all();
        $this->differences->goneFor(DifferenceKind::OursOnly, 'payment_id', array_values(array_map(strval(...), $close)));
    }

    /** Paid here on one of these days, and in no file of the bank until now. It closes by itself when a later file has it. */
    private function missing(BankFileOrder $order): void
    {
        $now = $this->clock->now()->utc()->format('Y-m-d H:i:s.uP');
        DB::insert(<<<'SQL'
            INSERT INTO money_differences (kind, payment_id, expected_paisa, found_paisa, found_at, last_seen_at, created_at, updated_at)
            SELECT 'ours_only', p.id, coalesce(p.confirmed_paisa, p.amount_taka * 100), 0, x.now, x.now, x.now, x.now
            FROM payments p, (SELECT ?::timestamptz AS now) x
            WHERE p.status IN ('paid','partially_refunded','refunded') AND p.paid_at >= ? AND p.paid_at < ? AND p.gateway = ? AND p.session_key IS NOT NULL
              AND NOT EXISTS (SELECT 1 FROM settlement_rows s WHERE s.payment_id = p.id AND s.kind = 'payment')
              AND NOT EXISTS (SELECT 1 FROM money_differences d WHERE d.payment_id = p.id AND d.kind = 'ours_only' AND d.status = 'solved')
            ON CONFLICT (kind, payment_id, refund_id, settlement_row_id, ledger_account_id, invoice_id, wallet_payout_id) WHERE status = 'open' DO NOTHING
            SQL, [$now, DhakaTime::dayStart($order->from)->utc()->format('Y-m-d H:i:sP'), DhakaTime::dayStart($order->to)->addDay()->utc()->format('Y-m-d H:i:sP'), $order->gateway]);
    }

    private function assertNew(string $hash): void
    {
        if (SettlementImport::query()->whereRaw("file_sha256 = decode(?, 'hex')", [bin2hex($hash)])->exists()) {
            throw new PaymentProblem('bank_file_known', 422, 'file');
        }
    }

    /** Money that is in the books is not booked again, whatever file it comes in. Some known lines refuse the whole file: the sum has to be one that a person can check. */
    private function assertNoKnownLines(BankFile $file): void
    {
        $known = $this->known->of($file->rows);
        if ($known === []) {
            return;
        }
        if (count($known) < count($file->rows)) {
            $lines = array_keys($known);
            throw new PaymentProblem('bank_file_lines_known', 422, 'file', ['lines' => implode(', ', array_slice($lines, 0, self::NAMED)).(count($lines) > self::NAMED ? ' ...' : ''), 'count' => count($lines)]);
        }
        $before = SettlementImport::query()->whereKey(array_values(array_unique($known)))->latest()->latest('id')->firstOrFail();
        throw new PaymentProblem('bank_file_lines_all_known', 422, 'file', ['from' => DateFormat::date($before->period_start), 'to' => DateFormat::date($before->period_end)]);
    }

    private static function halfUp(int $paisa): int
    {
        return intdiv($paisa + 50, 100);
    }

    private static function taka(int $paisa): string
    {
        return ($paisa < 0 ? '-' : '').number_format(intdiv(abs($paisa), 100)).'.'.str_pad((string) (abs($paisa) % 100), 2, '0', STR_PAD_LEFT);
    }
}
