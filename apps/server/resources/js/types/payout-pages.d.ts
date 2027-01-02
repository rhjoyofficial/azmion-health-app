// The finance pages about the money of doctors (plan-WP-13 decisions 38 to 40). They name doctors, and no
// patient and no consult.
import type { CursorMeta } from '../kit/data/list-query';

export type OfficePayoutAccount = {
    method: 'bank' | 'mfs';
    /** Finance compares it with the name of the doctor. */
    holder: string;
    /** The bank, or `bkash`, `nagad`. */
    provider: string;
    branch: string | null;
    last4: string;
};

/** The doctor did not come and the rule gave back less than all: nobody earned what is left. */
export type LeftShareRow = {
    id: string;
    doctorName: string;
    leftTaka: number;
    /** We paid a part of the consult: of what goes back, that part comes to us and not to the patient. */
    hasDiscount: boolean;
    since: string;
    paymentUrl: string | null;
    askUrl: string | null;
    /** `waits`: somebody asked, and a second person has to answer. */
    whyNot: 'own_side' | 'waits' | null;
};

export type LeftShareList = { rows: LeftShareRow[]; hasMore: boolean };

/** Why no batch may pay this doctor now. */
export type PayoutProblem =
    | 'payout_no_account'
    | 'payout_on_hold'
    | 'payout_account_new'
    | 'payout_below_zero';

/** The same for the last payout of a doctor who has left. */
export type LastPayoutProblem =
    | 'payout_no_account'
    | 'payout_on_hold'
    | 'payout_account_new'
    | 'payout_below_zero'
    | 'last_payout_open'
    | 'last_payout_too_small';

/**
 * Consults of the last days of which our own discounts paid a large part, and by how many people. A signal, not a verdict:
 * nothing stops by it. Red: more than the numbers of the setting.
 */
export type DiscountSignal = {
    consults: number;
    ofConsults: number;
    taka: number;
    payers: number;
    days: number;
    isRed: boolean;
};

export type OfficeWithdrawalRow = {
    id: string;
    doctorName: string;
    amountTaka: number;
    askedAt: string;
    readyTaka: number;
    account: OfficePayoutAccount | null;
    problem: PayoutProblem | null;
    /** The own money, or that of the family: another person does it. */
    isOwnSide: boolean;
    /** Null: no consult like that. */
    signal: DiscountSignal | null;
    decideUrl: string | null;
    stopUrl: string | null;
};

export type PayoutHoldRow = {
    id: string;
    doctorName: string;
    reason: 'recovery_paired' | 'by_hand';
    since: string;
    /** Null: the system. */
    openedBy: string | null;
    /** Somebody has asked already: a second person answers on the first page of finance. */
    isAsked: boolean;
    liftUrl: string | null;
};

/** A doctor who has left and is still owed something: finance starts the last payout. */
export type LeftDoctorRow = {
    id: string;
    doctorName: string;
    readyTaka: number;
    /** Not ready yet: from consults of the last days. */
    waitingTaka: number;
    account: OfficePayoutAccount | null;
    problem: LastPayoutProblem | null;
    /** Somebody has asked already: a second person answers on the first page of finance. */
    isAsked: boolean;
    /** The same for another account. */
    isAccountAsked: boolean;
    isOwnSide: boolean;
    askUrl: string | null;
    /** Why nobody, or not this viewer, may change the account now; the word is `money_office.account_problem.<value>`. */
    accountProblem:
        | 'hold_own_recovery'
        | 'payout_on_hold'
        | 'left_account_phone_new'
        | null;
    changeAccountUrl: string | null;
};

/** The answer of `accountUrl`. */
export type WholePayoutAccount = Omit<OfficePayoutAccount, 'last4'> & {
    number: string;
};

export type WithdrawalsPage = {
    /** Oldest first. */
    requests: { data: OfficeWithdrawalRow[]; meta: CursorMeta };
    /** Agreed, and in no batch yet. */
    approved: { rows: OfficeWithdrawalRow[]; hasMore: boolean };
    holds: { rows: PayoutHoldRow[]; hasMore: boolean };
    left: { rows: LeftDoctorRow[]; hasMore: boolean };
    /** The day in Dhaka. */
    today: string;
    batchUrl: string | null;
};

export type BatchStatus = 'draft' | 'approved' | 'paid' | 'cancelled';

export type BatchRow = {
    id: string;
    status: BatchStatus;
    scheduledFor: string;
    totalTaka: number;
    itemsCount: number;
    url: string;
};

export type BatchesPage = {
    batches: { data: BatchRow[]; meta: CursorMeta };
};

/**
 * payouts_stopped: somebody stopped the payouts of this doctor. make_anew: another account since the draft was made.
 * account_changed: another account since the approval. below_zero: a refund took more than the doctor had left.
 */
export type ItemNotice =
    | 'payouts_stopped'
    | 'make_anew'
    | 'account_changed'
    | 'below_zero';

export type BatchItemRow = {
    id: string;
    doctorName: string;
    amountTaka: number;
    status: 'pending' | 'paid' | 'failed';
    /** Null: it was removed, some time after the payment. */
    account: OfficePayoutAccount | null;
    /** Gives the whole number, after the PIN, to whoever sends the money now. Each look is written down. */
    accountUrl: string | null;
    last4: string | null;
    reference: string | null;
    markedAt: string | null;
    /** The bank sent it back after it was paid. */
    returnedAt: string | null;
    /** Of a line that is not marked yet: to be read before the number and before the money is sent. */
    notices: ItemNotice[];
    /** Somebody has said that it failed or came back, and a second person has not answered yet. */
    waitsSince: string | null;
    paidUrl: string | null;
    failedUrl: string | null;
    returnedUrl: string | null;
};

export type BatchPage = {
    batch: BatchRow & { madeBy: string | null; approvedBy: string | null };
    items: BatchItemRow[];
    isOwnSide: boolean;
    isMaker: boolean;
    approveUrl: string | null;
    cancelUrl: string | null;
    /** POST with /csv or /xlsx behind it, after the PIN: the open lines with the whole account numbers (BankListFile). */
    bankListUrl: string | null;
    listUrl: string;
};

/** The file itself, in base64: it stands nowhere on the server. */
export type BankListFile = { name: string; mime: string; content: string };

export type PayoutPageComponents = {
    'admin/money/withdrawals': WithdrawalsPage;
    'admin/money/batches': BatchesPage;
    'admin/money/batch': BatchPage;
};
