// The own money of a doctor (plan-WP-13 decisions 37 to 40): sums only. No page of it says which consult waits.
import type { AuthProblem, SecondStepMethod } from './auth-pages';

type StepUp = { url: string; method: SecondStepMethod; minutes: number };

export type WithdrawalState =
    | 'requested'
    | 'approved'
    | 'in_payout'
    | 'paid'
    | 'failed'
    | 'rejected'
    | 'cancelled';

export type WithdrawalRow = {
    id: string;
    amountTaka: number;
    state: WithdrawalState;
    askedAt: string;
    reason: string | null;
    /** `reason` is a word of `earnings.reason`, not a sentence of finance. */
    isOurReason: boolean;
    paidAt: string | null;
    accountLast4: string | null;
    reference: string | null;
    cancelUrl: string | null;
    statementUrl: string | null;
};

export type DutyPayRow = {
    id: string;
    endedAt: string;
    taka: number;
    isReady: boolean;
    readyAt: string | null;
};

export type EarningsPageProps = {
    stepUp: StepUp;
    problem: AuthProblem | null;
    /** Below zero: a refund took more than there was. */
    readyTaka: number;
    waitingTaka: number;
    inPayoutTaka: number;
    paidTaka: number;
    minimumTaka: number;
    /** How much more is needed before anything can be withdrawn. */
    missingTaka: number;
    holdDays: number;
    account: { method: PayoutMethod; provider: string; last4: string } | null;
    hasOpenRequest: boolean;
    withdrawals: {
        data: WithdrawalRow[];
        meta: Record<string, number | string | boolean | null>;
    };
    shifts: DutyPayRow[];
    withdrawUrl: string | null;
    accountUrl: string;
};

export type PayoutMethod = 'bank' | 'mfs';

export type PayoutAccountPageProps = {
    stepUp: StepUp;
    problem: AuthProblem | null;
    doctorName: string;
    account: {
        method: PayoutMethod;
        holder: string;
        provider: string;
        branch: string | null;
        last4: string;
    } | null;
    changedAt: string | null;
    waitHours: number;
    /** Null: the office has to speak to the doctor first. */
    saveUrl: string | null;
    backUrl: string;
};

/** Page name => props (tests/Support/DoctorMoneyPagesContract.php reads it). */
export type EarningsPageComponents = {
    'console/earnings/index': EarningsPageProps;
    'console/earnings/account': PayoutAccountPageProps;
};
