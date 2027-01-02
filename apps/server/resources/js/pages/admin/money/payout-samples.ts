// Invented rows for the tests and pictures of the finance pages about payouts. No real person stands here.
import type {
    BatchItemRow,
    BatchPage,
    BatchesPage,
    LeftDoctorRow,
    OfficeWithdrawalRow,
    PayoutHoldRow,
    WithdrawalsPage,
} from '@/types/payout-pages';

const HOME = '/admin/money';
const lastPage = { limit: 20, has_more: false, next_cursor: null };

export const wanted: OfficeWithdrawalRow = {
    id: 'w-1',
    doctorName: 'Dr Shirin Akter',
    amountTaka: 2000,
    askedAt: '2027-01-15T06:00:00Z',
    readyTaka: 5000,
    account: {
        method: 'bank',
        holder: 'Shirin Akter',
        provider: 'City Bank',
        branch: 'Dhanmondi',
        last4: '0123',
    },
    problem: null,
    isOwnSide: false,
    signal: null,
    decideUrl: `${HOME}/withdrawals/w-1/decide`,
    stopUrl: `${HOME}/payout-holds/d-1`,
};

export const agreed: OfficeWithdrawalRow = {
    ...wanted,
    id: 'w-2',
    amountTaka: 1500,
    decideUrl: `${HOME}/withdrawals/w-2/decide`,
};

export const agreedToo: OfficeWithdrawalRow = {
    ...agreed,
    id: 'w-3',
    doctorName: 'Dr Kamal Hossain',
    amountTaka: 12_345_678,
    account: {
        method: 'mfs',
        holder: 'মোহাম্মদ কামাল হোসেন চৌধুরী',
        provider: 'bkash',
        branch: null,
        last4: '4567',
    },
    decideUrl: `${HOME}/withdrawals/w-3/decide`,
    stopUrl: `${HOME}/payout-holds/d-3`,
};

export const notNow: OfficeWithdrawalRow = {
    ...agreed,
    id: 'w-4',
    doctorName: 'Dr Nusrat Jahan',
    problem: 'payout_account_new',
    decideUrl: `${HOME}/withdrawals/w-4/decide`,
};

export const stopped: PayoutHoldRow = {
    id: 'h-1',
    doctorName: 'Dr Rezaul Karim',
    reason: 'recovery_paired',
    since: '2027-01-14T06:00:00Z',
    openedBy: null,
    isAsked: false,
    liftUrl: `${HOME}/payout-holds/d-9/lift`,
};

export const gone: LeftDoctorRow = {
    id: 'd-7',
    doctorName: 'Dr Anwara Begum',
    readyTaka: 4200,
    waitingTaka: 300,
    account: agreed.account,
    problem: null,
    isAsked: false,
    isAccountAsked: false,
    isOwnSide: false,
    askUrl: `${HOME}/last-payouts/d-7`,
    accountProblem: null,
    changeAccountUrl: `${HOME}/left-doctors/d-7/account`,
};

export const goneToo: LeftDoctorRow = {
    ...gone,
    id: 'd-8',
    doctorName: 'Dr Mizanur Rahman',
    readyTaka: 240,
    waitingTaka: 0,
    problem: 'last_payout_too_small',
    askUrl: null,
    isAccountAsked: true,
    changeAccountUrl: null,
};

export const withdrawals: WithdrawalsPage = {
    requests: { data: [wanted], meta: lastPage },
    approved: { rows: [agreed, agreedToo, notNow], hasMore: false },
    holds: { rows: [stopped], hasMore: false },
    left: { rows: [gone, goneToo], hasMore: false },
    today: '2027-01-15',
    batchUrl: `${HOME}/batches`,
};

export const toPay: BatchItemRow = {
    id: 'i-1',
    doctorName: 'Dr Shirin Akter',
    amountTaka: 1500,
    status: 'pending',
    account: agreed.account,
    accountUrl: `${HOME}/batches/b-1/items/i-1/account`,
    last4: '0123',
    reference: null,
    markedAt: null,
    returnedAt: null,
    notices: ['payouts_stopped', 'account_changed', 'below_zero'],
    paidUrl: `${HOME}/batches/b-1/items/i-1/paid`,
    failedUrl: `${HOME}/batches/b-1/items/i-1/failed`,
    returnedUrl: null,
    waitsSince: null,
};

export const wasPaid: BatchItemRow = {
    ...toPay,
    id: 'i-2',
    doctorName: 'Dr Kamal Hossain',
    status: 'paid',
    account: null,
    accountUrl: null,
    last4: '4567',
    reference: 'BANK-77',
    markedAt: '2027-01-16T06:00:00Z',
    notices: [],
    paidUrl: null,
    failedUrl: null,
    returnedUrl: `${HOME}/batches/b-1/items/i-2/returned`,
};

export const batch: BatchPage = {
    batch: {
        id: 'b-1',
        status: 'approved',
        scheduledFor: '2027-01-18',
        totalTaka: 3000,
        itemsCount: 2,
        url: `${HOME}/batches/b-1`,
        madeBy: 'Nadia Rahman',
        approvedBy: 'Rafiq Hasan',
    },
    items: [toPay, wasPaid],
    isOwnSide: false,
    isMaker: false,
    approveUrl: null,
    cancelUrl: null,
    bankListUrl: `${HOME}/batches/b-1/bank-list`,
    listUrl: `${HOME}/batches`,
};

export const draft: BatchPage = {
    ...batch,
    batch: { ...batch.batch, status: 'draft', approvedBy: null },
    items: [
        {
            ...toPay,
            accountUrl: null,
            notices: ['make_anew'],
            paidUrl: null,
            failedUrl: null,
        },
    ],
    approveUrl: `${HOME}/batches/b-1/approve`,
    cancelUrl: `${HOME}/batches/b-1/cancel`,
    bankListUrl: null,
};

export const batches: BatchesPage = {
    batches: {
        data: [draft.batch, batch.batch].map(
            ({ madeBy: _made, approvedBy: _approved, ...row }) => row,
        ),
        meta: lastPage,
    },
};
