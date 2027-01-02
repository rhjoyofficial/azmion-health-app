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
import type { LeftShareList, OfficePayoutAccount } from './payout-pages';
import type { CursorMeta } from '@/kit/data/list-query';
import type { AccountStepUp } from '@/types/accounts-pages';
import type { AuthProblem } from '@/types/auth-pages';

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

/** The kinds of a price line; the word is `payments.line.<value>`. `wallet` and the discounts are below zero. */
export type PriceLineKind =
    | 'doctor_service'
    | 'service_item'
    | 'platform_fee'
    | 'fee_difference'
    | 'perk_discount'
    | 'loyalty_discount'
    | 'coupon_discount'
    | 'token_discount'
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
    /** Why it comes back (`refunds.reason_code`); the word is `payments.reason.<value>`. */
    reason: string;
    /** All that comes back: into the wallet and to the card or bKash. An open due that was netted is not in it. */
    backTaka: number;
    walletTaka: number;
    nettedTaka: number;
    decidedAt: string;
    /** When the bank said that it has arrived; null: not yet. */
    doneAt: string | null;
    /** Only beside `toWalletUrl`, and only while it is still to come: when the money is sent to the bank by itself. */
    leavesAt: string | null;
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
/** What a code and tokens do to the price. The steps come by themselves and stand in the lines. */
export type PriceDiscount = {
    /** Asks for the sums with another code or other tokens (POST `coupon`, `use_tokens`; the answer is a PriceAnswer). It writes nothing. */
    url: string;
    /** False: codes are paused, for everybody. */
    takesCodes: boolean;
    /** The code that counts now, as we write it. */
    code: string | null;
    codeTaka: number;
    usesTokens: boolean;
    /** So much of it could be paid with tokens; 0: no switch. */
    mostTokenTaka: number;
    mostTokens: number;
    /** All own tokens that may be used now, and those that end first; `at` is their last moment. */
    freeTokens: number;
    firstEnd: { at: string; tokens: number } | null;
};

export type PriceAnswer = {
    withWallet: Quote | null;
    withoutWallet: Quote;
    /** Null: nothing makes this less (an open amount that is paid alone). */
    discount: PriceDiscount | null;
};

export type PayPage = {
    /** The bar "acting for", from the person in the address; null for the own person. */
    barName: string | null;
    /** Until when the time is kept. */
    payBy: string;
    /** Money for it is looked at, until then at the latest. Meanwhile the page asks for none, and the server refuses it. */
    checkedUntil: string | null;
    /** Money that came for it before cannot buy it and goes back by itself: the page says that this is a new payment. */
    firstGoesBack: boolean;
    /** To the millisecond: the page counts the seconds from here, whatever the clock of the phone says. */
    serverNow: string;
    walletTaka: number;
    /** The own payment that runs takes a part from the wallet: "use my wallet" stands as it was chosen. */
    usesWallet: boolean;
    /** What "use my wallet" switches between. Null: nothing in the wallet, so no switch. */
    withWallet: Quote | null;
    withoutWallet: Quote;
    discount: PriceDiscount | null;
    /** Somebody else pays right now: the button reads "pay instead" and sends `instead`. */
    isPaidByAnother: boolean;
    /** A payment that runs: an own one for this booking, or another one that holds an open due of the person (N11). Null: none, or it may not be named. */
    running: 'this' | 'due' | null;
    /** `this`: what became of it (the wait page). `due`: the pay page of that booking. */
    runningUrl: string | null;
    /** Ends the running payment, this one or the one that holds the due. */
    stopUrl: string | null;
    isPractice: boolean;
    /** Null: paying is paused, for everybody. */
    payUrl: string | null;
    /** The way back: the booking, or the wallet for an open amount that is paid alone. */
    bookingUrl: string;
    /** An open amount of before, without a booking: no time is kept for it. */
    isDueAlone: boolean;
    /** An order at a partner and not a booking: `bookingUrl` leads to the order. */
    isOrder: boolean;
    /** A talk for a doctor on duty and not a booking: `bookingUrl` leads to it. */
    isChat: boolean;
};

/** Who: payer. It asks `stateUrl` again every few seconds, slower with time. */
export type WaitPage = {
    state: PaymentStateAnswer;
    stateUrl: string;
    /** Null when the viewer may not see the booking any more. */
    bookingUrl: string | null;
    /** An order at a partner and not a booking: `bookingUrl` leads to the order. */
    isOrder: boolean;
    /** A talk for a doctor on duty and not a booking: `bookingUrl` leads to it. */
    isChat: boolean;
    /** Null: nothing is left to pay, or too late. */
    payAgainUrl: string | null;
    /** The payment under "my payments": where the money is. Null for a health worker, who has no such page. */
    paymentUrl: string | null;
};

/** The JSON of `stateUrl`, and of GET /api/v1/payments/{payment} inside `data`. */
export type PaymentStateAnswer = {
    status: PaymentStatus;
    /**
     * The words of the page. `asking`: the bank has not answered. `wrong_sum`: another sum or currency than ours; it goes back, and paying
     * again is right. `unused`: paid, but the time was gone; the money comes back.
     */
    ends:
        | 'asking'
        | 'paid'
        | 'failed'
        | 'held'
        | 'wrong_sum'
        | 'unused'
        | 'over';
};

/** What became of the money of one basket; the word is `payments.basket.<value>`. `unused`: it came, bought nothing and goes back. */
export type MyPaymentState =
    | 'under_way'
    | 'held'
    | 'unused'
    | 'not_paid'
    | 'paid'
    | 'free'
    | 'partially_refunded'
    | 'refunded';

export type MyPaymentRow = {
    id: string;
    state: MyPaymentState;
    /** All the money that came for it, also what was paid twice; before any came, the sum that was asked for. */
    totalTaka: number;
    /** All that is decided to go back, from `refunds`. */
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
    /** Only papers whose file is there. */
    papers: PaperLink[];
    /** The receipt is being made: it may take some minutes. */
    isPaperBeingMade: boolean;
    /** Null when the viewer may not see the booking any more. */
    bookingUrl: string | null;
    /** An order at a partner and not a booking: `bookingUrl` leads to the order. */
    isOrder: boolean;
    /** A talk for a doctor on duty and not a booking: `bookingUrl` leads to it. */
    isChat: boolean;
    /** Null: nothing was paid, or a request is open. */
    askRefundUrl: string | null;
    isRefundAsked: boolean;
    /** The sentence of the office to the last request, when it was no refund. */
    refundAnswer: string | null;
    listUrl: string;
};

// ---------------------------------------------------------------- The wallet and what is still to pay (WP-13b)

/** What moved in the wallet; the word is `payments.wallet.move.<value>`. */
export type WalletMoveKind =
    | 'set_aside'
    | 'came_back'
    | 'paid'
    | 'due_paid'
    | 'difference_paid'
    | 'difference_back'
    | 'refund'
    | 'gift'
    | 'corrected'
    | 'sent_out'
    | 'out_came_back'
    | 'other';

export type WalletMove = {
    id: string;
    what: WalletMoveKind;
    /** Below zero: it left the wallet. */
    taka: number;
    at: string;
};

/** An amount that is still to pay. No word of what it was for: a family shares the phone. */
export type DueRow = {
    id: string;
    taka: number;
    at: string;
    /** Somebody pays it right now. */
    isAtBank: boolean;
    payUrl: string | null;
};

/** `returned`: it was paid, and the bank sent it back. The word is `payments.wallet.out_state.<value>`. */
export type WalletPayoutState =
    | 'requested'
    | 'approved'
    | 'initiated'
    | 'paid'
    | 'failed'
    | 'refused'
    | 'returned';

export type WalletPayoutRow = {
    id: string;
    state: WalletPayoutState;
    taka: number;
    /** The end of the account; null: back to the card or bKash number it came from. */
    lastFour: string | null;
    at: string;
    /** To an account: not before this moment. Null once it has ended. */
    paidAfter: string | null;
    stopUrl: string | null;
};

/** What can leave the wallet, and how. */
export type WalletOutFacts = {
    mostTaka: number;
    /** Paid from the wallet first. */
    dueTaka: number;
    /** The part that goes back to a card or bKash number; only the rest needs an account. */
    cardTaka: number;
    /** So long an account waits before it is paid. */
    waitHours: number;
    /** The word is `payments.wallet.why_not.<value>`. */
    whyNot: 'empty' | 'payout_runs' | 'due_in_basket' | 'dues_first' | null;
    askUrl: string | null;
};

/** Who: payer. */
export type WalletPage = {
    freeTaka: number;
    /** Set aside for a payment that runs. */
    heldTaka: number;
    dues: DueRow[];
    out: WalletOutFacts;
    payouts: WalletPayoutRow[];
    moves: { data: WalletMove[]; meta: CursorMeta };
    stepUp: AccountStepUp;
    problem: AuthProblem | null;
};

/** Who: whoever may read the payments of this person (scope `payments`). */
export type DuesPage = {
    barName: string | null;
    dues: { data: DueRow[]; meta: CursorMeta };
    walletUrl: string;
};

// ---------------------------------------------------------------- Finance (group C, papers: D)

/** What somebody asked for and a second person has to answer; the word is `money_office.asks.<value>`. */
export type WaitingAsk =
    | 'refund'
    | 'office_cancel'
    | 'no_show'
    | 'release'
    | 'refuse'
    | 'arrived'
    | 'not_arrived'
    | 'item_failed'
    | 'item_returned'
    | 'payout_hold_lift'
    | 'share_to_doctor'
    | 'last_payout'
    | 'left_account'
    | 'share_to_patient'
    | 'payout'
    | 'payout_failed'
    | 'payout_returned'
    | 'wallet_up'
    | 'wallet_down'
    | 'waive'
    | 'partner_share'
    | 'coupon'
    | 'step'
    | 'earn_rule'
    | 'setting';

/** Why this viewer has no button; the word is `money_office.why_not.<value>`. */
export type WhyNot = 'own_side' | 'asked_yourself' | 'no_right' | 'recovered';

/**
 * One thing that waits for a second person: a refund (all rows of one request together) or a row of `money_approvals`. The note is that
 * of the colleague who asked, never the words of a patient.
 */
export type WaitingRow = {
    /** Of the refund or of the approval: a key for the list, no address. */
    id: string;
    asks: WaitingAsk;
    /** Null for a setting: no money moves. */
    amountTaka: number | null;
    /** The setting and its new value, the code or the step and what it gives, or our new share of a partner, in words; null for everything else. */
    setting: string | null;
    /** The doctor whose payout it is about: the second person looks for this name in the statement of the bank. Or the partner whose share changes. */
    whose: string | null;
    /** The account that a doctor who has left is to get, for whoever may answer; null for everybody and everything else. */
    account: OfficePayoutAccount | null;
    /** Gives the whole number, one at a time, after the PIN. */
    accountUrl: string | null;
    /** A refund by hand: true: we alone bear it; false: the doctor gives back their part. Null for everything else. */
    weAlone: boolean | null;
    /** The name of the colleague; null: nobody knows any more. */
    askedBy: string | null;
    note: string | null;
    askedAt: string;
    /** When the question runs out by itself; null: never. */
    endsAt: string | null;
    /** Null: no payment, or the viewer may not read payments. */
    paymentUrl: string | null;
    approveUrl: string | null;
    refuseUrl: string | null;
    /** Null when there are buttons. */
    whyNot: WhyNot | null;
};

/** Oldest first. `hasMore`: these have to be answered before the next ones show. */
export type WaitingList = {
    rows: WaitingRow[];
    hasMore: boolean;
};

/** How the last nightly check with the bank went (decision 42). Before the first one: no date, no end, nothing red. */
export type NightCheck = {
    /** The day in Dhaka, YYYY-MM-DD; null before the first run. */
    lastNight: string | null;
    /** Null while it runs, or when it was stopped. */
    endedAt: string | null;
    /** Null with `endedAt`. */
    tookSeconds: number | null;
    /** How many payments and refunds nobody asked the bank about. */
    notAsked: number;
    /** The limit of a day was the reason. */
    isLimitReached: boolean;
    isRed: boolean;
    /** Why the bank cannot be asked: a finished sentence in the language of the reader. */
    bankShut: string | null;
};

export type MoneyHomePage = {
    /** Owed to patients: the balance of 2210. */
    owedTaka: number;
    heldCount: number;
    /** Everything that waits for a second person. */
    waitingCount: number;
    /** Refunds that do not go on by themselves: our tries are over, or the bank says nothing clear. */
    stuckCount: number;
    /** Patients who asked for money back and have no answer. */
    requestCount: number;
    /** Open differences between us and the bank (group E finds them). A stuck refund is counted above, not here. */
    differenceCount: number;
    /** When the oldest of them was found. */
    differencesSince: string | null;
    /** Of them, open for too long (group E sends it). */
    redDifferenceCount?: number;
    /** Group E sends it. */
    night?: NightCheck;
    waiting: WaitingList;
    /** `refunds` is null without the right to give refunds. */
    urls: {
        payments: string;
        held: string;
        refunds: string | null;
        papers: string;
        differences: string | null;
    };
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

/** A payment that is held, and what this viewer can do about it. */
export type HeldPayment = {
    /** What the bank confirmed, in paisa: it may be no whole taka. Null for another currency; the panel of the bank says which. */
    confirmedPaisa: number | null;
    /** When it goes back by itself; null: never. */
    goesBackAt: string | null;
    /** Null: only a risky one can be let through, or the viewer may not decide, or it is the own side. */
    releaseUrl: string | null;
    refuseUrl: string | null;
    /** It is only asked for: a second person has to agree. */
    releaseNeedsSecond: boolean;
    refuseNeedsSecond: boolean;
    whyNot: 'own_side' | 'no_right' | null;
};

/** A refund by hand of the basket of this payment. */
export type HandRefundForm = {
    url: string;
    checkoutId: string;
    /** What can still go back, an open due included. It goes back with the press; another sum by now is a refusal. */
    leftTaka: number;
    /** The part of `leftTaka` that is an open due: it is closed first, and no money leaves for it. */
    dueTaka: number;
    /** The consult is over: the doctor can bear their part. Before, only we do. */
    canBeShared: boolean;
    /** Above this sum a second person has to agree, counted over 24 hours. */
    aloneUpToTaka: number;
};

/** The wallet of whoever paid. */
export type PayerWallet = {
    freeTaka: number;
    aloneUpToTaka: number;
    /** Null: not for this viewer. */
    adjustUrl: string | null;
};

export type FinancePaymentPage = {
    payment: FinancePaymentRow;
    /** The number of the bank for this payment: what somebody types in its panel. */
    bankNumber: string | null;
    /** The name of the login, or null. No phone. Missing: this viewer reads no payer, and no wallet either. */
    payerName?: string | null;
    lines: PriceLine[];
    refunds: FinanceRefundRow[];
    papers: PaperLink[];
    waiting: WaitingRow[];
    /** The open request of the patient, for whoever may give refunds. */
    request: RefundRequestOpen | null;
    /** Null: it is not held. */
    held: HeldPayment | null;
    /** Null: nothing is left, a due of it is at the bank right now, or not for this viewer. */
    handRefund: HandRefundForm | null;
    wallet: PayerWallet | null;
    listUrl: string;
};

export type FinanceRefundRow = {
    id: string;
    status: RefundStatus;
    /** `refunds.reason_code`; the word is `payments.reason.<value>`. */
    reason: string;
    amountTaka: number;
    walletTaka: number;
    toSendTaka: number;
    /** What we called it at the bank: what somebody looks for in its panel. Null: not sent. */
    bankNumber: string | null;
    /** Who asked; null: the system or the patient. */
    askedBy: string | null;
    createdAt: string;
    /** Why a person has to look; null: it goes on by itself. `tries_over`: the bank refused it as often as we try. `unclear`: nobody knows. */
    stuck: 'tries_over' | 'unclear' | null;
    /** Null when only the wallet paid. */
    paymentUrl: string | null;
    /** Each null when it is not possible now, or not for this viewer. */
    againUrl: string | null;
    toWalletUrl: string | null;
    panelUrl: string | null;
};

/** Without the reason: that is shown for one opened request only. */
export type RefundRequestRow = {
    id: string;
    askedAt: string;
    paidTaka: number;
    /** A colleague wrote it down for the patient. */
    byOffice: boolean;
    openUrl: string;
};

/** One request, opened. */
export type RefundRequestOpen = {
    id: string;
    askedAt: string;
    paidTaka: number;
    byOffice: boolean;
    reason: string;
    paymentUrl: string | null;
    /** Null: the own side. */
    answerUrl: string | null;
};

/** What waits stands first: an asked refund never runs out by itself. */
export type FinanceRefundsPage = {
    waiting: WaitingList;
    /** Oldest first; `hasMore` as in WaitingList. */
    stuck: { rows: FinanceRefundRow[]; hasMore: boolean };
    requests: { rows: RefundRequestRow[]; hasMore: boolean };
    leftShares: LeftShareList;
    /** The one in the address (`?request=`). Null: none, or it is answered. */
    request: RefundRequestOpen | null;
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

export type FinanceDueRow = {
    id: string;
    status: 'open' | 'paid' | 'waived';
    /** What is still to pay, or what was paid or let go. */
    taka: number;
    /** What a refund has taken off it. */
    nettedTaka: number;
    /** Missing: this viewer reads no payer. */
    payerName?: string | null;
    at: string;
    isAtBank: boolean;
    /** Somebody has asked for it: a second person has to agree. */
    isAsked: boolean;
    waiveUrl: string | null;
    whyNot: 'own_side' | null;
};

/** The open ones, unless the filter says another state. */
export type FinanceDuesPage = {
    dues: { data: FinanceDueRow[]; meta: CursorMeta };
    aloneUpToTaka: number;
};

/** What has to be typed in the bank. */
export type PayoutAccountFacts = {
    bank: string;
    branch: string;
    number: string;
};

export type FinanceWalletPayoutRow = {
    id: string;
    status:
        | 'requested'
        | 'approved'
        | 'initiated'
        | 'paid'
        | 'failed'
        | 'refused';
    taka: number;
    payerName: string | null;
    isToCard: boolean;
    accountName: string | null;
    lastFour: string | null;
    /** POST, JSON (PayoutAccountFacts). Only while it has to be paid, and never for the own side. */
    accountUrl: string | null;
    /** To a card: what the bank calls it in its panel. */
    bankNumber: string | null;
    /** Paid by hand: what the bank calls it. */
    reference: string | null;
    at: string;
    payAfter: string | null;
    endedAt: string | null;
    /** It was paid, and the bank sent it back. */
    isReturned: boolean;
    /** The bank says nothing clear for days. */
    isUnclear: boolean;
    isAsked: boolean;
    whyNot: 'own_side' | null;
    paymentUrl: string | null;
    askUrl: string | null;
    /** What a second person can be asked now. */
    asks: 'pay' | 'failed' | 'returned' | null;
    refuseUrl: string | null;
    paidUrl: string | null;
    panelUrl: string | null;
};

export type FinanceWalletPayoutsPage = {
    /** Oldest first: what needs a hand. */
    open: { rows: FinanceWalletPayoutRow[]; hasMore: boolean };
    payouts: { data: FinanceWalletPayoutRow[]; meta: CursorMeta };
};

// ---------------------------------------------------------------- Component names

export type PaymentPageComponents = {
    'dev/practice-bank': PracticeBankPage;
    'patient/payments/pay': PayPage;
    'patient/payments/wait': WaitPage;
    'patient/payments/index': MyPaymentsPage;
    'patient/payments/show': MyPaymentPage;
    'patient/payments/wallet': WalletPage;
    'patient/payments/dues': DuesPage;
    'admin/money/index': MoneyHomePage;
    'admin/money/payments': FinancePaymentsPage;
    'admin/money/payment': FinancePaymentPage;
    'admin/money/refunds': FinanceRefundsPage;
    'admin/money/papers': FinancePapersPage;
    'admin/money/dues': FinanceDuesPage;
    'admin/money/wallet-payouts': FinanceWalletPayoutsPage;
};
