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

/** Inertia component => its props. */
export type PerkPageComponents = {
    'admin/perks/coupons': CouponsPage;
    'admin/perks/steps': StepsPage;
};
