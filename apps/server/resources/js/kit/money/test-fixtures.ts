// What the server sends for the patient's pages about money (types/payment-pages.d.ts), for tests and the gallery.
import type {
    MyPaymentPage,
    MyPaymentRow,
    PayPage,
    RefundTrack,
    WaitPage,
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
    isPaidByAnother: false,
    running: null,
    runningUrl: null,
    stopUrl: null,
    isPractice: false,
    payUrl: PAY_AT,
    bookingUrl: BOOKING_AT,
};

export const waitPage: WaitPage = {
    state: { status: 'pending', ends: 'asking' },
    stateUrl: STATE_AT,
    bookingUrl: BOOKING_AT,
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
    askRefundUrl: `${PAYMENT_AT}/refund-request`,
    isRefundAsked: false,
    refundAnswer: null,
    listUrl: '/app/payments',
};
