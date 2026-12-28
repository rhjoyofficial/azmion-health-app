// The props contract of every page of WP-13a, and the answers of its API (plan-WP-13, step 1). The groups B, C and D build against it;
// Tests\Support\PaymentPagesContract is its reader, and each page test compares what its controller really sends with the type here.
//
// Rules every type below follows:
// - Every exported type is one object or one list of quoted words, so a test can read every field.
// - Money is whole taka as an integer, worked out by the server; a page adds nothing up. A moment is ISO 8601 in UTC.
// - Every address a page opens or posts to arrives as a prop, or it is null and the button is not shown. A page never builds one.
// - Who reads what: payer = the login that paid or wants to pay; side = whoever may pay for this person today (own, manager, caregiver
//   with the scopes `bookings` and `payments`); finance = `payments.ledger.read`. Anybody else gets a 404 and no props.
// - Never a speciality, a reason, a form or another word of health, on no page, in no answer and in no address.
// - Never the name of another login that pays the same booking (N13), and never a word about a booking the viewer may not see (N11).
// - A PaymentProblem comes back in Inertia's shared `errors` under its field (`total` or `form`), with its code and its facts in
//   `flash.payment_problem` (PaymentProblemFlash): a page that offers another button asks the code, never the words.
// - A list goes by cursor, 20 rows, newest first, and says no total.
import type { CursorMeta } from '@/kit/data/list-query';

// ---------------------------------------------------------------- Shared words

/** App\Modules\Payments\Enums\PaymentStatus; the word is `payments.state.<value>`. */
export type PaymentStatus =
    | 'initiated'
    | 'pending'
    | 'on_hold'
    | 'closed'
    | 'paid'
    | 'failed'
    | 'cancelled'
    | 'expired'
    | 'refunded'
    | 'partially_refunded';

/** App\Modules\Payments\Enums\CheckoutStatus. */
export type CheckoutStatus =
    | 'open'
    | 'awaiting_payment'
    | 'paid'
    | 'free'
    | 'expired'
    | 'cancelled'
    | 'refunded'
    | 'partially_refunded';

/** App\Modules\Payments\Enums\RefundStatus. */
export type RefundStatus =
    | 'requested'
    | 'approved'
    | 'initiated'
    | 'succeeded'
    | 'failed'
    | 'rejected';

/** The kinds of a price line; the word is `payments.line.<value>`. `wallet` is below zero. */
export type PriceLineKind =
    | 'doctor_service'
    | 'platform_fee'
    | 'due'
    | 'wallet';

/** App\Modules\Payments\Gateway\PracticeButton; the word is `dev.bank.button.<value>`. */
export type PracticeButton =
    | 'paid'
    | 'failed'
    | 'late'
    | 'twice'
    | 'risky'
    | 'wrong_amount'
    | 'says_nothing';

// ---------------------------------------------------------------- Parts

export type PriceLine = {
    kind: PriceLineKind;
    taka: number;
};

/** The lines of one way to pay: with the wallet or without it. */
export type Quote = {
    lines: PriceLine[];
    to_pay_taka: number;
};

/** `flash.payment_problem`, once, after a refusal. `code` is a word of `payment_errors`. */
export type PaymentProblemFlash = {
    code: string;
    /** `price_changed`: `quote`. `below_minimum`: `minimum`. `refund_changed`: `taka`. `due_in_other_payment`: `checkout_id`, only for whoever may see that payment. */
    facts: Record<string, unknown>;
};

/** One refund, as the payer reads it. */
export type RefundTrack = {
    id: string;
    status: RefundStatus;
    /** All that comes back: into the wallet and to the card or bKash. An open due that was netted is not in it. */
    backTaka: number;
    walletTaka: number;
    nettedTaka: number;
    decidedAt: string;
    /** When the bank said that it has arrived; null: not yet. */
    doneAt: string | null;
    /** "Into my wallet instead"; null once it was sent, or when nothing goes to a card. */
    toWalletUrl: string | null;
};

/** A receipt, an invoice or a credit note: a signed address that opens the file. */
export type PaperLink = {
    kind: 'receipt' | 'invoice' | 'credit_note';
    number: string;
    url: string;
};

// ---------------------------------------------------------------- The practice bank (lead)

/** On a developer's computer only. Who: payer. */
export type PracticeBankPage = {
    totalTaka: number;
    /** Until when the time is kept. "Late" is known a minute after it. */
    payBy: string;
    buttons: PracticeButton[];
    pressUrl: string;
    backUrl: string;
};

// ---------------------------------------------------------------- Patient (group B)

/** Who: side. The quote is made anew at every visit; the total of the chosen one goes back with the press. */
export type PayPage = {
    /** Until when the time is kept. */
    payBy: string;
    walletTaka: number;
    /** What "use my wallet" switches between. Null: nothing in the wallet, so no switch. */
    withWallet: Quote | null;
    withoutWallet: Quote;
    /** Somebody else pays right now: the button reads "pay instead" and sends `instead`. */
    isPaidByAnother: boolean;
    /** An own attempt is running at the bank: go on there. */
    runningUrl: string | null;
    /** Ends the running payment, this one or the one that holds the due. */
    stopUrl: string | null;
    isPractice: boolean;
    payUrl: string;
    bookingUrl: string;
};

/** Who: payer. It asks `stateUrl` again every few seconds, slower with time. */
export type WaitPage = {
    state: PaymentStateAnswer;
    stateUrl: string;
    bookingUrl: string;
    payAgainUrl: string | null;
};

/** The JSON of `stateUrl`, and of GET /api/v1/payments/{payment} inside `data`. */
export type PaymentStateAnswer = {
    status: PaymentStatus;
    /** The words of the page. `asking`: the bank has not answered. `unused`: paid, but the time was gone; the money comes back. */
    ends: 'asking' | 'paid' | 'failed' | 'held' | 'unused' | 'over';
};

export type MyPaymentRow = {
    id: string;
    status: CheckoutStatus;
    totalTaka: number;
    /** All that was given back so far. */
    backTaka: number;
    at: string;
    url: string;
};

/** Who: payer. */
export type MyPaymentsPage = {
    payments: { data: MyPaymentRow[]; meta: CursorMeta };
};

/** Who: payer. */
export type MyPaymentPage = {
    payment: MyPaymentRow;
    lines: PriceLine[];
    refunds: RefundTrack[];
    papers: PaperLink[];
    /** Null when the viewer may not see the booking any more. */
    bookingUrl: string | null;
    /** Null: nothing was paid, or a request is open. */
    askRefundUrl: string | null;
    isRefundAsked: boolean;
    listUrl: string;
};

// ---------------------------------------------------------------- Finance (group C, papers: D)

export type MoneyHomePage = {
    /** Owed to patients: the balance of 2210. */
    owedTaka: number;
    heldCount: number;
    /** Refunds, office cancels and requests that wait for a second person. */
    waitingCount: number;
    requestCount: number;
    /** Red differences of the last night (group E). */
    differenceCount: number;
    urls: { payments: string; refunds: string; papers: string };
};

export type FinancePaymentRow = {
    id: string;
    status: PaymentStatus;
    amountTaka: number;
    gateway: 'sslcommerz' | 'practice';
    tranId: string;
    holdReason: 'risk' | 'amount' | 'currency' | null;
    unusedReason:
        | 'too_late'
        | 'cancelled_before'
        | 'paid_twice'
        | 'basket_changed'
        | 'held_refused'
        | null;
    at: string;
    url: string;
};

export type FinancePaymentsPage = {
    payments: { data: FinancePaymentRow[]; meta: CursorMeta };
};

export type FinancePaymentPage = {
    payment: FinancePaymentRow;
    /** The name of the login, or null. No phone. */
    payerName: string | null;
    lines: PriceLine[];
    refunds: FinanceRefundRow[];
    papers: PaperLink[];
    /** Null: not held, or the viewer may not decide, or it is the own side. */
    releaseUrl: string | null;
    refuseUrl: string | null;
    /** A refund by hand of this payment. */
    refundUrl: string | null;
    listUrl: string;
};

export type FinanceRefundRow = {
    id: string;
    status: RefundStatus;
    /** `refunds.reason_code`. */
    reason: string;
    amountTaka: number;
    toSendTaka: number;
    /** Who asked; null: the system. */
    askedBy: string | null;
    createdAt: string;
    paymentUrl: string;
    /** Each null when it is not possible now, or not for this viewer. */
    approveUrl: string | null;
    refuseUrl: string | null;
    againUrl: string | null;
    toWalletUrl: string | null;
    panelUrl: string | null;
};

export type RefundRequestRow = {
    id: string;
    reason: string;
    askedAt: string;
    paidTaka: number;
    paymentUrl: string;
    answerUrl: string | null;
};

/** What waits stands first: an asked refund never runs out by itself. */
export type FinanceRefundsPage = {
    waiting: FinanceRefundRow[];
    requests: RefundRequestRow[];
    refunds: { data: FinanceRefundRow[]; meta: CursorMeta };
};

export type FinancePaperRow = {
    number: string;
    kind: 'receipt' | 'invoice' | 'credit_note';
    totalTaka: number;
    issuedAt: string;
    url: string | null;
};

export type FinancePapersPage = {
    papers: { data: FinancePaperRow[]; meta: CursorMeta };
};

// ---------------------------------------------------------------- Component names

export type PaymentPageComponents = {
    'dev/practice-bank': PracticeBankPage;
    'patient/payments/pay': PayPage;
    'patient/payments/wait': WaitPage;
    'patient/payments/index': MyPaymentsPage;
    'patient/payments/show': MyPaymentPage;
    'admin/money/index': MoneyHomePage;
    'admin/money/payments': FinancePaymentsPage;
    'admin/money/payment': FinancePaymentPage;
    'admin/money/refunds': FinanceRefundsPage;
    'admin/money/papers': FinancePapersPage;
};
