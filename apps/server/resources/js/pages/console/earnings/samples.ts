// Invented rows for the tests and pictures of the pages about the own money. No real doctor stands here.
import type {
    EarningsPageProps,
    PayoutAccountPageProps,
    WithdrawalRow,
} from '@/types/earnings-pages';

const HOME = '/console/earnings';
const stepUp = {
    url: '/console/step-up',
    method: 'pin',
    minutes: 10,
} as const;

export const asked: WithdrawalRow = {
    id: 'w-1',
    amountTaka: 2000,
    state: 'requested',
    askedAt: '2027-01-15T06:00:00Z',
    reason: null,
    isOurReason: false,
    paidAt: null,
    accountLast4: null,
    reference: null,
    cancelUrl: `${HOME}/withdrawals/w-1/cancel`,
    statementUrl: null,
};

export const paid: WithdrawalRow = {
    ...asked,
    id: 'w-2',
    amountTaka: 12_500,
    state: 'paid',
    paidAt: '2027-01-10T06:00:00Z',
    accountLast4: '0123',
    reference: 'BANK-77',
    cancelUrl: null,
    statementUrl: `${HOME}/statements/i-2?signature=s`,
};

export const sentBack: WithdrawalRow = {
    ...asked,
    id: 'w-3',
    state: 'rejected',
    reason: 'অ্যাকাউন্টের নামটি আপনার নামের সঙ্গে মেলে না।',
    cancelUrl: null,
};

export const notCovered: WithdrawalRow = {
    ...sentBack,
    id: 'w-4',
    reason: 'not_covered',
    isOurReason: true,
};

export const earnings: EarningsPageProps = {
    stepUp,
    problem: null,
    readyTaka: 5000,
    waitingTaka: 1250,
    inPayoutTaka: 0,
    paidTaka: 12_500,
    minimumTaka: 1000,
    missingTaka: 0,
    holdDays: 7,
    account: { method: 'bank', provider: 'City Bank', last4: '0123' },
    hasOpenRequest: false,
    withdrawals: {
        data: [asked, paid, sentBack, notCovered],
        meta: { limit: 20, has_more: false, next_cursor: null },
    },
    shifts: [
        {
            id: 's-1',
            endedAt: '2027-01-14T18:00:00Z',
            taka: 600,
            isReady: false,
            readyAt: '2027-01-21T18:00:00Z',
        },
    ],
    withdrawUrl: `${HOME}/withdrawals`,
    accountUrl: `${HOME}/account`,
};

/** A refund took more than there was, and nothing was ever withdrawn. */
export const belowZero: EarningsPageProps = {
    ...earnings,
    readyTaka: -300,
    missingTaka: 1300,
    withdrawUrl: null,
    account: null,
    withdrawals: { ...earnings.withdrawals, data: [] },
    shifts: [],
};

export const account: PayoutAccountPageProps = {
    stepUp,
    problem: null,
    doctorName: 'Dr Shirin Akter',
    account: {
        method: 'bank',
        holder: 'Shirin Akter',
        provider: 'City Bank',
        branch: 'Dhanmondi',
        last4: '0123',
    },
    changedAt: '2027-01-02T06:00:00Z',
    waitHours: 48,
    saveUrl: `${HOME}/account`,
    backUrl: HOME,
};
