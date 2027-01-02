// Invented rows for the tests and pictures of the finance pages. No real person stands here.
import type {
    FinanceDueRow,
    FinanceDuesPage,
    FinancePaymentPage,
    FinancePaymentRow,
    FinancePaymentsPage,
    FinanceRefundRow,
    FinanceRefundsPage,
    FinanceWalletPayoutRow,
    FinanceWalletPayoutsPage,
    MoneyHomePage,
    NightCheck,
    RefundRequestOpen,
    WaitingRow,
} from '@/types/payment-pages';
import type { LeftShareRow } from '@/types/payout-pages';

const HOME = '/admin/money';

export const asked: WaitingRow = {
    id: 'r-1',
    asks: 'refund',
    amountTaka: 3000,
    setting: null,
    whose: null,
    account: null,
    accountUrl: null,
    weAlone: true,
    askedBy: 'Nadia Rahman',
    note: 'লাইন তিনবার কেটে গেছে, রোগী কথা শেষ করতে পারেননি।',
    askedAt: '2027-01-14T05:10:00Z',
    endsAt: null,
    paymentUrl: `${HOME}/payments/p-1`,
    approveUrl: `${HOME}/refunds/r-1/approve`,
    refuseUrl: `${HOME}/refunds/r-1/refuse`,
    whyNot: null,
};

export const ofMyOwn: WaitingRow = {
    ...asked,
    id: 'r-2',
    asks: 'office_cancel',
    amountTaka: 1250,
    weAlone: null,
    note: null,
    approveUrl: null,
    refuseUrl: null,
    whyNot: 'asked_yourself',
};

export const toRelease: WaitingRow = {
    ...asked,
    id: 'a-1',
    asks: 'release',
    amountTaka: 2600,
    weAlone: null,
    note: 'The bank said on the phone that the card is fine.',
    endsAt: '2027-01-22T05:10:00Z',
    approveUrl: `${HOME}/approvals/a-1/approve`,
    refuseUrl: `${HOME}/approvals/a-1/refuse`,
};

export const aSetting: WaitingRow = {
    ...toRelease,
    id: 'a-2',
    asks: 'setting',
    amountTaka: null,
    setting: 'Second person above (taka): 5000',
    paymentUrl: null,
};

const wentWell: NightCheck = {
    lastNight: '2027-01-14',
    endedAt: '2027-01-14T20:41:12Z',
    tookSeconds: 672,
    notAsked: 0,
    isLimitReached: false,
    isRed: false,
    bankShut: null,
};

/** The nightly comparison with the bank, in every state it can have. */
export const nights = {
    'went well': wentWell,
    'never ran': {
        ...wentWell,
        lastNight: null,
        endedAt: null,
        tookSeconds: null,
    },
    running: { ...wentWell, endedAt: null, tookSeconds: null },
    'some left': { ...wentWell, tookSeconds: 45, notAsked: 12 },
    'limit reached': { ...wentWell, notAsked: 1310, isLimitReached: true },
    red: { ...wentWell, isRed: true },
    'red with a number': {
        ...wentWell,
        endedAt: null,
        tookSeconds: null,
        notAsked: 1240,
        isRed: true,
    },
    // The sentence is the server's.
    'bank shut': {
        ...wentWell,
        notAsked: 58,
        isRed: true,
        bankShut:
            'Nobody can pay online now, and the bank cannot be asked: our SSLCommerz account is not set up on this server. Please tell the technical team.',
    },
} satisfies Record<string, NightCheck>;

export const home: MoneyHomePage = {
    owedTaka: 123456,
    heldCount: 2,
    waitingCount: 4,
    stuckCount: 1,
    requestCount: 3,
    differenceCount: 0,
    differencesSince: null,
    redDifferenceCount: 0,
    night: nights['went well'],
    waiting: { rows: [asked, ofMyOwn, toRelease, aSetting], hasMore: false },
    urls: {
        payments: `${HOME}/payments`,
        held: `${HOME}/payments?filter[status]=on_hold`,
        refunds: `${HOME}/refunds`,
        papers: `${HOME}/papers`,
        differences: `${HOME}/differences`,
    },
};

export const paid: FinancePaymentRow = {
    id: 'p-1',
    status: 'paid',
    amountTaka: 3000,
    gateway: 'sslcommerz',
    tranId: 'DR270114P7K2M9QX4T',
    holdReason: null,
    unusedReason: null,
    at: '2027-01-14T04:30:00Z',
    url: `${HOME}/payments/p-1`,
};

export const heldRow: FinancePaymentRow = {
    ...paid,
    id: 'p-2',
    status: 'on_hold',
    amountTaka: 2600,
    tranId: 'DR270115P3W8N5RZ6V',
    holdReason: 'risk',
    url: `${HOME}/payments/p-2`,
};

export const twice: FinancePaymentRow = {
    ...paid,
    id: 'p-3',
    status: 'partially_refunded',
    unusedReason: 'paid_twice',
    url: `${HOME}/payments/p-3`,
};

export const listOf = <T>(data: T[], next: string | null = null) => ({
    data,
    meta: { limit: 20, next_cursor: next, has_more: next !== null },
});

export const payments: FinancePaymentsPage = {
    payments: listOf([heldRow, paid, twice], 'c2'),
};

export const arrived: FinanceRefundRow = {
    id: 'f-1',
    status: 'succeeded',
    reason: 'patient_cancel',
    amountTaka: 500,
    walletTaka: 120,
    toSendTaka: 0,
    bankNumber: 'DR270110R8C3J7YB2H',
    askedBy: null,
    createdAt: '2027-01-10T04:30:00Z',
    stuck: null,
    paymentUrl: `${HOME}/payments/p-1`,
    againUrl: null,
    toWalletUrl: null,
    panelUrl: null,
};

export const triesOver: FinanceRefundRow = {
    ...arrived,
    id: 'f-2',
    status: 'approved',
    walletTaka: 0,
    toSendTaka: 500,
    bankNumber: null,
    stuck: 'tries_over',
    againUrl: `${HOME}/refunds/f-2/again`,
    toWalletUrl: `${HOME}/refunds/f-2/to-wallet`,
};

export const unclear: FinanceRefundRow = {
    ...arrived,
    id: 'f-3',
    status: 'initiated',
    reason: 'complaint',
    walletTaka: 0,
    toSendTaka: 500,
    askedBy: 'Nadia Rahman',
    stuck: 'unclear',
    panelUrl: `${HOME}/refunds/f-3/panel`,
};

export const request: RefundRequestOpen = {
    id: 'q-1',
    askedAt: '2027-01-13T11:20:00Z',
    paidTaka: 3000,
    byOffice: false,
    reason: 'ডাক্তারের কথা শোনা যাচ্ছিল না। আমি টাকা ফেরত চাই।',
    paymentUrl: `${HOME}/payments/p-1`,
    answerUrl: `${HOME}/refund-requests/q-1/answer`,
};

export const leftShare: LeftShareRow = {
    id: 'e-1',
    doctorName: 'Dr Shirin Akter',
    leftTaka: 200,
    hasDiscount: false,
    since: '2027-01-15T06:00:00Z',
    paymentUrl: `${HOME}/payments/p-1`,
    askUrl: `${HOME}/left-shares/e-1`,
    whyNot: null,
};

export const refunds: FinanceRefundsPage = {
    leftShares: {
        rows: [
            leftShare,
            { ...leftShare, id: 'e-2', askUrl: null, whyNot: 'waits' },
            { ...leftShare, id: 'e-3', askUrl: null, whyNot: 'own_side' },
        ],
        hasMore: false,
    },
    waiting: { rows: [asked], hasMore: false },
    stuck: { rows: [triesOver, unclear], hasMore: false },
    requests: {
        rows: [
            {
                id: 'q-1',
                askedAt: request.askedAt,
                paidTaka: 3000,
                byOffice: true,
                openUrl: `${HOME}/refunds?request=q-1`,
            },
        ],
        hasMore: false,
    },
    request: null,
    refunds: listOf([unclear, arrived]),
};

export const onePayment: FinancePaymentPage = {
    payment: paid,
    bankNumber: '2701141030AbCdEfGhIjKl',
    payerName: 'মোছাম্মৎ আনোয়ারা বেগম চৌধুরী',
    lines: [
        { kind: 'doctor_service', taka: 2400 },
        { kind: 'platform_fee', taka: 600 },
    ],
    refunds: [],
    papers: [{ kind: 'receipt', number: 'R-2027-000123', url: '/papers/1' }],
    waiting: [],
    request: null,
    held: null,
    handRefund: {
        url: `${HOME}/refunds`,
        checkoutId: 'c-1',
        leftTaka: 3000,
        dueTaka: 100,
        canBeShared: true,
        aloneUpToTaka: 2000,
    },
    wallet: { freeTaka: 0, aloneUpToTaka: 2000, adjustUrl: null },
    listUrl: `${HOME}/payments`,
};

export const heldPayment: FinancePaymentPage = {
    ...onePayment,
    payment: heldRow,
    papers: [],
    handRefund: null,
    held: {
        confirmedPaisa: 260000,
        goesBackAt: '2027-01-15T04:30:00Z',
        releaseUrl: `${HOME}/payments/p-2/release`,
        refuseUrl: `${HOME}/payments/p-2/refuse`,
        releaseNeedsSecond: true,
        refuseNeedsSecond: false,
        whyNot: null,
    },
};

export const wrongAmount: FinancePaymentPage = {
    ...heldPayment,
    payment: { ...heldRow, holdReason: 'amount' },
    held: {
        confirmedPaisa: 50050,
        goesBackAt: null,
        releaseUrl: null,
        refuseUrl: `${HOME}/payments/p-2/refuse`,
        releaseNeedsSecond: true,
        refuseNeedsSecond: true,
        whyNot: null,
    },
};

export const openDue: FinanceDueRow = {
    id: 'd-1',
    status: 'open',
    taka: 200,
    nettedTaka: 50,
    payerName: 'মোছাম্মৎ আনোয়ারা বেগম চৌধুরী',
    at: '2027-01-14T05:10:00Z',
    isAtBank: false,
    isAsked: false,
    waiveUrl: `${HOME}/dues/d-1/waive`,
    whyNot: null,
};

export const dues: FinanceDuesPage = {
    dues: {
        data: [
            openDue,
            { ...openDue, id: 'd-2', isAtBank: true, waiveUrl: null },
            { ...openDue, id: 'd-3', isAsked: true, waiveUrl: null },
            { ...openDue, id: 'd-4', whyNot: 'own_side', waiveUrl: null },
        ],
        meta: { limit: 20, has_more: true, next_cursor: 'next' },
    },
    aloneUpToTaka: 2000,
};

/** Asked for by a patient: a second person has to agree before anything is paid. */
export const askedOut: FinanceWalletPayoutRow = {
    id: 'w-1',
    status: 'requested',
    taka: 1200,
    payerName: 'মোছাম্মৎ আনোয়ারা বেগম চৌধুরী',
    isToCard: false,
    accountName: 'Anwara Begum Chowdhury',
    lastFour: '0123',
    accountUrl: null,
    bankNumber: null,
    reference: null,
    at: '2027-01-14T05:10:00Z',
    payAfter: '2027-01-16T05:10:00Z',
    endedAt: null,
    isReturned: false,
    isUnclear: false,
    isAsked: false,
    whyNot: null,
    paymentUrl: null,
    askUrl: `${HOME}/wallet-payouts/w-1/ask`,
    asks: 'pay',
    refuseUrl: `${HOME}/wallet-payouts/w-1/refuse`,
    paidUrl: null,
    panelUrl: null,
};

/** Agreed, and the 48 hours are over. */
export const toPayOut: FinanceWalletPayoutRow = {
    ...askedOut,
    id: 'w-2',
    status: 'approved',
    accountUrl: `${HOME}/wallet-payouts/w-2/account`,
    askUrl: `${HOME}/wallet-payouts/w-2/ask`,
    asks: 'failed',
    refuseUrl: null,
    paidUrl: `${HOME}/wallet-payouts/w-2/paid`,
};

/** Back to a card, and the bank says nothing clear. */
export const unclearOut: FinanceWalletPayoutRow = {
    ...askedOut,
    id: 'w-3',
    status: 'initiated',
    isToCard: true,
    accountName: null,
    lastFour: null,
    bankNumber: 'R7K2M9QX4T7K2M9QX4T7K2M9QX4T7K',
    payAfter: null,
    isUnclear: true,
    paymentUrl: `${HOME}/payments/p-1`,
    askUrl: null,
    asks: null,
    refuseUrl: null,
    panelUrl: `${HOME}/wallet-payouts/w-3/panel`,
};

export const paidOut: FinanceWalletPayoutRow = {
    ...askedOut,
    id: 'w-4',
    status: 'paid',
    reference: 'BEFTN 4711',
    payAfter: null,
    endedAt: '2027-01-16T06:10:00Z',
    askUrl: `${HOME}/wallet-payouts/w-4/ask`,
    asks: 'returned',
    refuseUrl: null,
};

export const payouts: FinanceWalletPayoutsPage = {
    open: { rows: [askedOut, toPayOut, unclearOut], hasMore: true },
    payouts: {
        data: [
            paidOut,
            {
                ...paidOut,
                id: 'w-5',
                isReturned: true,
                askUrl: null,
                asks: null,
            },
        ],
        meta: { limit: 20, has_more: true, next_cursor: 'next' },
    },
};
