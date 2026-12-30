// The finance pages about the bank and the books (plan-WP-13 decisions 41 and 43). The server fills them in
// App\Modules\Payments\Http\Support\BankPages; DoctorMoneyPagesContract compares both.
import type { CursorMeta } from '../kit/data/list-query';

export type BankFileRow = {
    id: string;
    /** Days in Dhaka, YYYY-MM-DD. */
    from: string;
    to: string;
    importedAt: string;
    importedBy: string | null;
    rowCount: number;
    /** Lines that found their payment or refund when the file was read. */
    matchedCount: number;
    /** Differences of its lines that nobody has answered yet. */
    openCount: number;
    /** What came into our bank account. Null: a file of before the books had paisa. */
    netPaisa: number | null;
    /** What the books have more (or less) than the bank, because they are in whole taka. */
    roundedPaisa: number | null;
};

export type BankHeadings = {
    number: string;
    amount: string;
    fee: string;
    day: string;
};

export type BankFilesPage = {
    files: { data: BankFileRow[]; meta: CursorMeta };
    gateway: 'sslcommerz' | 'practice';
    /** Of the last file; empty strings before the first one. */
    headings: BankHeadings;
    today: string;
    mostBytes: number;
    uploadUrl: string;
};

export type DifferenceKind =
    | 'bank_only'
    | 'ours_only'
    | 'amount'
    | 'twice'
    | 'refund_unknown'
    | 'unused_waits'
    | 'refund_amount'
    | 'ledger'
    | 'paper';

export type DifferenceRow = {
    id: string;
    kind: DifferenceKind;
    status: 'open' | 'solved' | 'gone';
    expectedPaisa: number | null;
    foundPaisa: number | null;
    /** What a person looks for at the bank, or the number of a paper. */
    number: string | null;
    /** The code of an account in the books. */
    account: string | null;
    foundAt: string;
    seenAt: string;
    isRed: boolean;
    solvedAt: string | null;
    solvedBy: string | null;
    note: string | null;
    paymentUrl: string | null;
    solveUrl: string | null;
    whyNot: 'own_side' | 'on_refunds' | null;
};

export type DifferencesPage = {
    differences: { data: DifferenceRow[]; meta: CursorMeta };
    redDays: number;
};

export type LedgerLine = {
    id: string;
    at: string;
    /** A word of `money_office.entry`. */
    kind: string;
    debitTaka: number;
    creditTaka: number;
    number: number;
};

export type LedgerPage = {
    accounts: string[];
    account: string;
    /** On its normal side. */
    balanceTaka: number;
    lines: { data: LedgerLine[]; meta: CursorMeta };
};

export type BankPageComponents = {
    'admin/money/bank-files': BankFilesPage;
    'admin/money/differences': DifferencesPage;
    'admin/money/ledger': LedgerPage;
};
