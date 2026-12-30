<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Support;

use App\Core\Http\InvalidListQuery;
use App\Core\Http\ListQuery;
use App\Core\Ledger\Book;
use App\Core\Ledger\ChartOfAccounts;
use App\Core\Ledger\LedgerAccounts;
use App\Core\Ledger\Models\JournalLine;
use App\Core\Settings\SettingsService;
use App\Core\Sheets\SheetReader;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Payments\Enums\DifferenceKind;
use App\Modules\Payments\Gateway\GatewayBinding;
use App\Modules\Payments\Models\MoneyDifference;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Models\SettlementImport;
use App\Modules\Payments\Models\SettlementRow;
use App\Modules\Payments\Support\DifferenceSides;
use App\Modules\Payments\Support\OwnSide;
use App\Modules\Payments\Support\StaffNames;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/** The props of the pages about the bank's files, the differences and the books (types/bank-pages.d.ts), each with a fixed number of questions. */
final readonly class BankPages
{
    public function __construct(
        private GatewayBinding $gateways,
        private LedgerAccounts $accounts,
        private DifferenceSides $sides,
        private OwnSide $ownSide,
        private SettingsService $settings,
        private Clock $clock,
    ) {}

    /** The payment company whose files are read here: the practice bank only where it may be used at all. */
    public function gateway(): string
    {
        return config('payments.gateway') === GatewayBinding::PRACTICE && $this->gateways->practiceIsAllowed() ? GatewayBinding::PRACTICE : GatewayBinding::SSLCOMMERZ;
    }

    /** @return array<string, mixed> BankFilesPage */
    public function files(Request $request): array
    {
        $page = ListQuery::from($request)->defaultSort('-created_at')->cursor(SettlementImport::query());
        $files = new Collection($page->data);
        $names = StaffNames::of($files->pluck('imported_by'));
        $open = MoneyDifference::query()->join('settlement_rows as s', 's.id', '=', 'money_differences.settlement_row_id')->where('money_differences.status', 'open')
            ->whereIn('s.import_id', $files->pluck('id'))->groupBy('s.import_id')->selectRaw('s.import_id, count(*) AS open_count')->toBase()->pluck('open_count', 'import_id');
        $last = SettlementImport::query()->where('gateway', $this->gateway())->whereNotNull('column_map')->orderByDesc('created_at')->orderByDesc('id')->first()?->column_map ?? [];

        return [
            'files' => ['data' => array_values($files->map(static fn (SettlementImport $file): array => [
                'id' => $file->id, 'from' => $file->period_start->format('Y-m-d'), 'to' => $file->period_end->format('Y-m-d'), 'importedAt' => $file->created_at->toIso8601ZuluString(),
                'importedBy' => $names[$file->imported_by] ?? null, 'rowCount' => $file->row_count, 'matchedCount' => $file->matched_count,
                'openCount' => (int) ($open[$file->id] ?? 0), 'netPaisa' => $file->net_paisa,
                // The books are in whole taka: what the rounding of the file left out.
                'roundedPaisa' => $file->net_paisa === null ? null : intdiv($file->net_paisa + 50, 100) * 100 - $file->net_paisa,
            ])->all()), 'meta' => $page->meta],
            'gateway' => $this->gateway(),
            'headings' => ['number' => $last['number'] ?? '', 'amount' => $last['amount'] ?? '', 'fee' => $last['fee'] ?? '', 'day' => $last['day'] ?? ''],
            'today' => DhakaTime::date($this->clock->now()),
            'mostBytes' => SheetReader::MAX_BYTES,
            'uploadUrl' => MoneyAddress::BANK_FILES,
        ];
    }

    /** @return array<string, mixed> DifferencesPage */
    public function differences(User $viewer, Request $request): array
    {
        $filter = $request->query('filter');
        $isClosed = is_array($filter) && ($filter['status'] ?? null) === 'closed';
        $page = ListQuery::from($request)->filters([
            'status' => static fn (Builder $query, string $status) => match ($status) {
                'closed' => $query->where('status', '<>', 'open'),
                default => throw InvalidListQuery::filter('status', 'Not a state of a difference.'),
            },
            'kind' => static fn (Builder $query, string $kind) => $query->where('kind', DifferenceKind::tryFrom($kind)->value ?? throw InvalidListQuery::filter('kind', 'Not a kind of difference.')),
        ])->defaultSort($isClosed ? '-solved_at' : 'found_at')->cursor($isClosed ? MoneyDifference::query() : MoneyDifference::query()->where('status', 'open'));

        return [
            'differences' => ['data' => $this->rows($viewer, new Collection($page->data)), 'meta' => $page->meta],
            'redDays' => $this->settings->int('reconciliation.red_after_days'),
        ];
    }

    /**
     * @param  Collection<int, MoneyDifference>  $rows
     * @return list<array<string, mixed>> of DifferenceRow
     */
    private function rows(User $viewer, Collection $rows): array
    {
        $sides = $this->sides->of($rows);
        $own = $this->ownSide->of($viewer, array_values(array_filter($sides)));
        $names = StaffNames::of($rows->pluck('solved_by'));
        $lines = SettlementRow::query()->whereKey($rows->pluck('settlement_row_id')->filter())->get()->keyBy('id');
        $refunds = Refund::query()->whereKey([...$rows->pluck('refund_id')->filter(), ...$lines->pluck('refund_id')->filter()])->get()->keyBy('id');
        $payments = Payment::query()->whereKey([...$rows->pluck('payment_id')->filter(), ...$lines->pluck('payment_id')->filter(), ...$refunds->pluck('payment_id')->filter()])->get()->keyBy('id');
        $accounts = DB::table('ledger_accounts')->whereIn('id', $rows->pluck('ledger_account_id')->filter())->pluck('code', 'id');
        $papers = DB::table('invoices')->whereIn('id', $rows->pluck('invoice_id')->filter())->pluck('number', 'id');
        $red = $this->clock->now()->subDays($this->settings->int('reconciliation.red_after_days'));
        $mayRead = Gate::forUser($viewer)->allows('payments.ledger.read');

        return array_values($rows->map(static function (MoneyDifference $row) use ($sides, $own, $names, $lines, $refunds, $payments, $accounts, $papers, $red, $mayRead): array {
            $line = $lines->get($row->settlement_row_id ?? '');
            $refund = $refunds->get($row->refund_id ?? $line->refund_id ?? '');
            $payment = $payments->get($row->payment_id ?? $line->payment_id ?? $refund->payment_id ?? '');
            $isOwn = $sides[$row->id] !== null && $own[OwnSide::key(...$sides[$row->id])];
            $isOpen = $row->status === 'open';

            return ['id' => $row->id, 'kind' => $row->kind, 'status' => $row->status, 'expectedPaisa' => $row->expected_paisa, 'foundPaisa' => $row->found_paisa,
                // What a person looks for at the bank: its own number first.
                'number' => $line->tran_id ?? $refund->gateway_refund_no ?? $payment->tran_id ?? $papers[$row->invoice_id] ?? null,
                'account' => $accounts[$row->ledger_account_id] ?? null,
                'foundAt' => $row->found_at->toIso8601ZuluString(), 'seenAt' => $row->last_seen_at->toIso8601ZuluString(), 'isRed' => $isOpen && $row->found_at->lessThanOrEqualTo($red),
                'solvedAt' => $row->solved_at?->toIso8601ZuluString(), 'solvedBy' => $names[$row->solved_by] ?? null, 'note' => $row->note,
                'paymentUrl' => $payment === null || ! $mayRead ? null : MoneyAddress::payment($payment->id),
                'solveUrl' => $isOpen && ! $isOwn && $row->kind !== DifferenceKind::RefundUnknown->value ? MoneyAddress::solve($row->id) : null,
                'whyNot' => match (true) {
                    ! $isOpen => null,
                    $row->kind === DifferenceKind::RefundUnknown->value => 'on_refunds',
                    $isOwn => 'own_side',
                    default => null,
                }];
        })->all());
    }

    /**
     * One account of the company. The accounts of patients and doctors are not here: each has a page of its own, for whoever may open it.
     *
     * @return array<string, mixed> LedgerPage
     */
    public function ledger(Request $request): array
    {
        $codes = self::companyAccounts();
        $filter = $request->query('filter');
        $code = is_array($filter) && is_string($filter['account'] ?? null) ? $filter['account'] : $codes[0];
        in_array($code, $codes, true) || throw InvalidListQuery::filter('account', 'Not an account of the company.');
        $day = static fn (string $name, string $value): string => preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) === 1 && checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4))
            ? $value : throw InvalidListQuery::filter($name, 'Not a day.');
        $accountId = $this->accounts->shared($code);
        $page = ListQuery::from($request)->filters([
            'account' => static fn (Builder $query): Builder => $query,
            'from' => static fn (Builder $query, string $from): Builder => $query->where('journal_lines.occurred_at', '>=', DhakaTime::dayStart($day('from', $from))->utc()),
            'to' => static fn (Builder $query, string $to): Builder => $query->where('journal_lines.occurred_at', '<', DhakaTime::dayStart($day('to', $to))->addDay()->utc()),
        ])->defaultSort('-occurred_at')->cursor(JournalLine::query()->where('account_id', $accountId)->with('entry'));

        return [
            'accounts' => $codes,
            'account' => $code,
            'balanceTaka' => (int) DB::table('ledger_balances')->where('account_id', $accountId)->value('balance'),
            'lines' => ['data' => array_values(array_map(static fn (JournalLine $line): array => [
                'id' => $line->id, 'at' => $line->occurred_at->toIso8601ZuluString(), 'kind' => $line->entry?->kind->value,
                'debitTaka' => $line->debit_amount, 'creditTaka' => $line->credit_amount, 'number' => $line->entry?->seq,
            ], $page->data)), 'meta' => $page->meta],
        ];
    }

    /** @return non-empty-list<string> the taka accounts that belong to nobody in particular, the bank first */
    public static function companyAccounts(): array
    {
        $codes = array_values(array_filter(ChartOfAccounts::codes(), static fn (string $code): bool => ChartOfAccounts::book($code) === Book::MoneyBdt
            && ChartOfAccounts::ownerType($code) === null && ! in_array($code, ChartOfAccounts::SEEDED_INACTIVE, true)));

        return $codes === [] ? ['1000-bank'] : $codes;
    }
}
