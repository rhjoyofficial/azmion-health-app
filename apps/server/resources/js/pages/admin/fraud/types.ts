// The props of the list of misuse (plan-WP-25, AD-24), as ListFraudSignals and ShowFraudSignal give them.
import type { Paginated } from '@/kit/data/list-query';

export type FraudSignalName =
    | 'many_accounts_one_device'
    | 'repeated_refunds'
    | 'coupon_abuse'
    | 'otp_flood'
    | 'other';

export type FraudRow = {
    id: string;
    signal: FraudSignalName;
    /** What a flood of codes was about, or which other rule it was. */
    kind: string | null;
    status: 'open' | 'dismissed' | 'confirmed';
    /** Households, refunds, logins or codes: what the rule counted. */
    amount: number;
    times: number;
    firstAt: string;
    lastAt: string;
    url: string;
};

export type FraudPage = {
    rows: Paginated<FraudRow>;
    /** The kinds this person may see. */
    signals: FraudSignalName[];
};

export type FraudFact = { key: string; value: number };

export type FraudLine = FraudRow & {
    isAboutDevice: boolean;
    network: string | null;
    facts: FraudFact[];
};

export type FraudPerson = { name: string; household: number };

export type FraudDecision = {
    byName: string | null;
    at: string | null;
    note: string | null;
    quietUntil: string | null;
};

export type FraudSignalPage = {
    line: FraudLine;
    people: FraudPerson[];
    morePeople: number;
    /** It is about the one who looks, or their family: no names, and no decision. */
    isOwnSide: boolean;
    /** The line should be about somebody, and no login was found: only an admin decides. */
    isNobodyFound: boolean;
    decision: FraudDecision | null;
    decideUrl: string | null;
    noteMin: number;
    quietDays: number;
};
