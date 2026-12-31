// What the office pages about discounts show in the tests.
import type { CouponRow, CouponsPage, StepRow } from '@/types/perks-pages';

export const at = '/admin/perks/coupons/c-1';

export const off: CouponRow = {
    id: 'c-1',
    code: 'OPENING',
    state: 'off',
    isWaiting: false,
    takaOff: 50,
    percentBp: null,
    mostTaka: null,
    minSpendTaka: 0,
    appliesTo: ['booking'],
    from: '2027-01-15',
    until: '2027-01-31',
    uses: 3,
    mostUses: 40,
    usesEach: 1,
    givenTaka: 150,
    canCostTaka: 2000,
    onUrl: `${at}/on`,
    offUrl: null,
    usesUrl: null,
    endUrl: `${at}/end`,
};
export const on: CouponRow = {
    ...off,
    id: 'c-2',
    code: 'TENPERCENT',
    state: 'on',
    takaOff: null,
    percentBp: 1000,
    mostTaka: 80,
    onUrl: null,
    offUrl: '/admin/perks/coupons/c-2/off',
    usesUrl: '/admin/perks/coupons/c-2/uses',
};
export const waits: CouponRow = {
    ...off,
    id: 'c-3',
    code: 'WAITING',
    isWaiting: true,
    onUrl: null,
    endUrl: null,
};
export const page: CouponsPage = {
    coupons: {
        data: [off, on, waits],
        meta: { limit: 20, has_more: false, next_cursor: null },
    },
    makeUrl: '/admin/perks/coupons',
    isPaused: false,
    today: '2027-01-15',
    aloneUpToTaka: 2000,
    example: { listTaka: 500, stepTaka: 50, tokensBp: 1000, ourTaka: 100 },
};
export const silver: StepRow = {
    id: 's-1',
    nameEn: 'Silver',
    nameBn: 'সিলভার',
    isOn: false,
    isWaiting: false,
    percentBp: 300,
    mostTaka: 100,
    appliesTo: ['booking', 'doctor_chat'],
    measure: 'spend_taka',
    threshold: 2000,
    onUrl: '/admin/perks/steps/loyalty/s-1/on',
    offUrl: null,
    termsUrl: null,
    namesUrl: '/admin/perks/steps/loyalty/s-1/names',
};
export const regular: StepRow = {
    ...silver,
    id: 's-2',
    nameEn: 'Regular',
    nameBn: 'নিয়মিত',
    isOn: true,
    mostTaka: null,
    measure: null,
    threshold: null,
    onUrl: null,
    offUrl: '/admin/perks/steps/shop/s-2/off',
    termsUrl: '/admin/perks/steps/shop/s-2/terms',
};
export const steps = {
    loyalty: {
        isPaused: false,
        makeUrl: '/admin/perks/steps/loyalty',
        rows: [silver],
    },
    shop: {
        isPaused: true,
        makeUrl: '/admin/perks/steps/shop',
        rows: [regular],
    },
};
