// The pages where the office gives discounts away (WP-14a): codes, loyalty steps and the tiers of the shop. Whole taka, basis points,
// days in Dhaka as "YYYY-MM-DD". An address that is null is a button that is not there.
import type { CursorMeta } from '@/kit/data/list-query';

export type PerkPurpose = 'booking' | 'doctor_chat' | 'package' | 'plan';

export type CouponState = 'on' | 'off' | 'over';

export type CouponRow = {
    id: string;
    code: string;
    state: CouponState;
    /** Somebody has asked: a second person answers on the first page of finance. */
    isWaiting: boolean;
    /** One of the two: so many taka, or a part of the price. */
    takaOff: number | null;
    percentBp: number | null;
    mostTaka: number | null;
    minSpendTaka: number;
    appliesTo: PerkPurpose[];
    from: string;
    /** The last day on which it works. */
    until: string;
    uses: number;
    /** Null: a code from before every code had a number. */
    mostUses: number | null;
    usesEach: number;
    givenTaka: number;
    canCostTaka: number | null;
    onUrl: string | null;
    offUrl: string | null;
    usesUrl: string | null;
    endUrl: string | null;
};

/** What we give away on one consult today, without a code. */
export type CouponExample = {
    listTaka: number;
    stepTaka: number;
    tokensBp: number;
    ourTaka: number;
};

export type CouponsPage = {
    coupons: { data: CouponRow[]; meta: CursorMeta };
    /** Null: the viewer only looks. */
    makeUrl: string | null;
    /** The setting that switches all codes off. */
    isPaused: boolean;
    today: string;
    aloneUpToTaka: number;
    example: CouponExample;
};

export type StepKind = 'loyalty' | 'shop';

export type StepMeasure = 'spend_taka' | 'paid_consults';

export type StepRow = {
    id: string;
    nameEn: string;
    nameBn: string;
    isOn: boolean;
    isWaiting: boolean;
    percentBp: number;
    mostTaka: number | null;
    appliesTo: PerkPurpose[];
    /** Only a loyalty step counts something. */
    measure: StepMeasure | null;
    threshold: number | null;
    onUrl: string | null;
    offUrl: string | null;
    termsUrl: string | null;
    namesUrl: string | null;
};

export type StepList = {
    isPaused: boolean;
    makeUrl: string | null;
    rows: StepRow[];
};

export type StepsPage = {
    loyalty: StepList;
    shop: StepList;
};

export type EarnRuleRow = {
    id: string;
    /** Goes back with every press: a press on an old page is refused. */
    version: string;
    name: string;
    isOn: boolean;
    isOver: boolean;
    isWaiting: boolean;
    /** One of the two. */
    tokensPerTaka: number | null;
    fixedTokens: number | null;
    /** What one consult earns by it, with the ceiling of today. */
    exampleTaka: number;
    exampleTokens: number;
    /** Null: for all. */
    bookingKind:
        | 'scheduled'
        | 'instant'
        | 'follow_up'
        | 'referral'
        | 'report_followup'
        | 'alert_followup'
        | null;
    mode: 'video' | 'audio' | null;
    speciality: string | null;
    isForDoctor: boolean;
    /** Null while it is for one doctor: the doctor has no name any more. */
    doctor: string | null;
    minTaka: number | null;
    maxTaka: number | null;
    /** The higher number counts when two rules fit. */
    priority: number;
    from: string;
    until: string | null;
    onUrl: string | null;
    offUrl: string | null;
};

export type EarnRulesPage = {
    rules: { data: EarnRuleRow[]; meta: CursorMeta };
    makeUrl: string | null;
    today: string;
    /** Without a rule. */
    defaultPerTaka: number;
    mostBp: number;
    /** Empty for a viewer who only looks. */
    specialities: { id: string; name: string }[];
};

export type TokenSource =
    | 'service_purchase'
    | 'shop_purchase'
    | 'invite'
    | 'refund_reissue';

export type PerkNumbersPage = {
    tokens: {
        open: number;
        worthTaka: number;
        /** For baskets that wait for the bank. */
        putAside: number;
        given: number;
        spent: number;
        ended: number;
        /** So many tokens are one taka of discount. */
        perTaka: number;
        perTakaPaid: number;
        mostBp: number;
    };
    days: number;
    sources: { source: TokenSource; tokens: number }[];
    inviteDays: number;
    invites: {
        isOpen: boolean;
        friends: number;
        counted: number;
        passedOver: number;
        /** How many people invited them. */
        inviters: number;
    };
};

/** Inertia component => its props. */
export type PerkPageComponents = {
    'admin/perks/coupons': CouponsPage;
    'admin/perks/steps': StepsPage;
    'admin/perks/earn-rules': EarnRulesPage;
    'admin/perks/tokens': PerkNumbersPage;
};
