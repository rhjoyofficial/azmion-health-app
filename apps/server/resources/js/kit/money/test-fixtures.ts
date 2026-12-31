// What the server sends for the patient's pages about money (types/payment-pages.d.ts), for tests and the gallery.
import type {
    DuesPage,
    MyPaymentPage,
    MyPaymentRow,
    PayPage,
    RefundTrack,
    WaitPage,
    WalletPage,
    WalletPayoutRow,
} from '@/types/payment-pages';

export const PAY_AT = '/app/people/p1/bookings/b1/pay';
export const BOOKING_AT = '/app/people/p1/bookings/b1';
export const STATE_AT = '/app/payments/t1/state';
export const PAYMENT_AT = '/app/payments/c1';

export const payPage: PayPage = {
    barName: null,
    payBy: '2027-01-15T06:10:00Z',
    checkedUntil: null,
    firstGoesBack: false,
    serverNow: '2027-01-15T06:00:00.000Z',
    walletTaka: 200,
    withWallet: {
        lines: [
            { kind: 'doctor_service', taka: 500 },
            { kind: 'due', taka: 50 },
            { kind: 'wallet', taka: -200 },
        ],
        to_pay_taka: 350,
    },
    usesWallet: false,
    withoutWallet: {
        lines: [
            { kind: 'doctor_service', taka: 500 },
            { kind: 'due', taka: 50 },
        ],
        to_pay_taka: 550,
    },
    discount: null,
    isPaidByAnother: false,
    running: null,
    runningUrl: null,
    stopUrl: null,
    isPractice: false,
    payUrl: PAY_AT,
    bookingUrl: BOOKING_AT,
    isDueAlone: false,
    isOrder: false,
    isChat: false,
};

export const waitPage: WaitPage = {
    state: { status: 'pending', ends: 'asking' },
    stateUrl: STATE_AT,
    bookingUrl: BOOKING_AT,
    isOrder: false,
    isChat: false,
    payAgainUrl: null,
    paymentUrl: PAYMENT_AT,
};

export const paymentRow: MyPaymentRow = {
    id: 'c1',
    state: 'paid',
    totalTaka: 550,
    backTaka: 0,
    at: '2027-01-15T06:03:00Z',
    url: PAYMENT_AT,
};

export const refundTrack: RefundTrack = {
    id: 'r1',
    status: 'initiated',
    reason: 'patient_cancel',
    backTaka: 250,
    walletTaka: 0,
    nettedTaka: 0,
    decidedAt: '2027-01-15T07:00:00Z',
    doneAt: null,
    leavesAt: null,
    toWalletUrl: null,
};

export const paymentPage: MyPaymentPage = {
    payment: paymentRow,
    lines: payPage.withoutWallet.lines,
    refunds: [],
    papers: [],
    isPaperBeingMade: false,
    bookingUrl: BOOKING_AT,
    isOrder: false,
    isChat: false,
    askRefundUrl: `${PAYMENT_AT}/refund-request`,
    isRefundAsked: false,
    refundAnswer: null,
    listUrl: '/app/payments',
};

export const DUE_AT = '/app/dues/d1/pay';
export const WALLET_AT = '/app/wallet';

/** An open amount, paid without a booking. */
export const dueAlone: PayPage = {
    ...payPage,
    walletTaka: 0,
    withWallet: null,
    withoutWallet: { lines: [{ kind: 'due', taka: 200 }], to_pay_taka: 200 },
    payUrl: DUE_AT,
    bookingUrl: WALLET_AT,
    isDueAlone: true,
};

const newest = { limit: 20, has_more: false, next_cursor: null };

export const duesPage: DuesPage = {
    barName: null,
    dues: {
        data: [
            {
                id: 'd1',
                taka: 200,
                at: '2027-01-14T06:00:00Z',
                isAtBank: false,
                payUrl: DUE_AT,
            },
            {
                id: 'd2',
                taka: 90,
                at: '2027-01-13T06:00:00Z',
                isAtBank: true,
                payUrl: null,
            },
        ],
        meta: newest,
    },
    walletUrl: WALLET_AT,
};

/** Asked for to an account, and it can still be stopped. */
export const payoutRow: WalletPayoutRow = {
    id: 'w1',
    state: 'requested',
    taka: 120,
    lastFour: '0123',
    at: '2027-01-15T06:00:00Z',
    paidAfter: '2027-01-17T06:00:00Z',
    stopUrl: `${WALLET_AT}/payouts/w1/stop`,
};

export const walletPage: WalletPage = {
    freeTaka: 700,
    heldTaka: 0,
    dues: [],
    out: {
        mostTaka: 700,
        dueTaka: 0,
        cardTaka: 500,
        waitHours: 48,
        whyNot: null,
        askUrl: `${WALLET_AT}/payouts`,
    },
    payouts: [],
    moves: {
        data: [
            {
                id: 'm2',
                what: 'paid',
                taka: -300,
                at: '2027-01-15T06:00:00Z',
            },
            {
                id: 'm1',
                what: 'refund',
                taka: 1000,
                at: '2027-01-14T06:00:00Z',
            },
        ],
        meta: newest,
    },
    stepUp: { url: '/step-up', method: 'pin', minutes: 5 },
    problem: null,
};
