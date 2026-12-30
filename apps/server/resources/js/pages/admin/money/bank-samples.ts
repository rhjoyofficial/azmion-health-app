// Invented rows for the tests and pictures of the pages about the bank and the books. No real person stands here.
import type {
    BankFilesPage,
    DifferenceRow,
    DifferencesPage,
    LedgerPage,
} from '@/types/bank-pages';

const HOME = '/admin/money';
const lastPage = { limit: 20, has_more: false, next_cursor: null };

export const bankFiles: BankFilesPage = {
    files: {
        data: [
            {
                id: 'f-2',
                from: '2027-01-08',
                to: '2027-01-14',
                importedAt: '2027-01-15T06:00:00Z',
                importedBy: 'Farid Finance',
                rowCount: 42,
                matchedCount: 40,
                openCount: 2,
                netPaisa: 2045075,
                roundedPaisa: 25,
            },
            {
                id: 'f-1',
                from: '2027-01-07',
                to: '2027-01-07',
                importedAt: '2027-01-08T06:00:00Z',
                importedBy: null,
                rowCount: 3,
                matchedCount: 3,
                openCount: 0,
                netPaisa: null,
                roundedPaisa: null,
            },
        ],
        meta: lastPage,
    },
    gateway: 'practice',
    headings: { number: 'Tran ID', amount: 'Amount', fee: 'Fee', day: '' },
    today: '2027-01-15',
    mostBytes: 5 * 1024 * 1024,
    uploadUrl: `${HOME}/bank-files`,
};

export const amountDiffers: DifferenceRow = {
    id: 'd-1',
    kind: 'amount',
    status: 'open',
    expectedPaisa: 50000,
    foundPaisa: 40050,
    number: 'DRD-2701-ABCDEFGHJKMNPQRST',
    account: null,
    foundAt: '2027-01-12T06:00:00Z',
    seenAt: '2027-01-15T06:00:00Z',
    isRed: true,
    solvedAt: null,
    solvedBy: null,
    note: null,
    paymentUrl: `${HOME}/payments/p-1`,
    solveUrl: `${HOME}/differences/d-1/solve`,
    whyNot: null,
};

export const refundUnknown: DifferenceRow = {
    ...amountDiffers,
    id: 'd-2',
    kind: 'refund_unknown',
    foundPaisa: null,
    isRed: false,
    paymentUrl: null,
    solveUrl: null,
    whyNot: 'on_refunds',
};

export const differences: DifferencesPage = {
    differences: {
        data: [
            amountDiffers,
            refundUnknown,
            {
                ...amountDiffers,
                id: 'd-3',
                kind: 'ledger',
                number: null,
                account: '1000-bank',
                isRed: false,
                solveUrl: null,
                whyNot: 'own_side',
            },
            {
                ...amountDiffers,
                id: 'd-4',
                kind: 'ours_only',
                status: 'solved',
                isRed: false,
                solvedAt: '2027-01-14T06:00:00Z',
                solvedBy: 'Farid Finance',
                note: 'The bank paid it by hand on Monday.',
                solveUrl: null,
            },
            {
                ...amountDiffers,
                id: 'd-5',
                kind: 'bank_only',
                status: 'gone',
                isRed: false,
                solvedAt: '2027-01-14T06:00:00Z',
                solveUrl: null,
            },
        ],
        meta: lastPage,
    },
    redDays: 2,
};

export const ledger: LedgerPage = {
    accounts: ['1000-bank', '1100-gateway-clearing', '4110-consult-revenue'],
    account: '1000-bank',
    balanceTaka: -1250,
    lines: {
        data: [
            {
                id: 'l-2',
                at: '2027-01-15T06:00:00Z',
                kind: 'payout_paid',
                debitTaka: 0,
                creditTaka: 2000,
                number: 118,
            },
            {
                id: 'l-1',
                at: '2027-01-14T06:00:00Z',
                kind: 'gateway_settlement',
                debitTaka: 750,
                creditTaka: 0,
                number: 97,
            },
        ],
        meta: lastPage,
    },
};
